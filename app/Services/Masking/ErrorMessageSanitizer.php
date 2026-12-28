<?php

namespace App\Services\Masking;

use App\Models\Connection;
use App\Models\MaskingRule;
use App\Services\Connections\DynamicConnectionFactory;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * The single path every stored or audited query error message goes through.
 *
 * Driver errors echo row values (`Duplicate entry 'bob@x.io'`, `Key (phone)=(...)`,
 * the SQL with its bindings), so a failed query's message would otherwise leak
 * exactly what the result store masks. The message is first cut down to what the
 * database says itself, without the statement it repeats (who reads the message
 * may see that SQL only literal-redacted), then stripped of the connection's own
 * coordinates (host, user, password, database) and masked with the connection's
 * rules like result data (ADR-014). Cutting never unmasks: the masker is given
 * the message as it was, too. The raw message belongs in the application log
 * only.
 */
class ErrorMessageSanitizer
{
    /** Stored when the real message cannot be made safe, or has no connection to mask it with. */
    public const FALLBACK_MESSAGE = 'Job failed; details in application log.';

    /** What redaction and masking write, so that a second pass knows its own output. */
    private const MASKED = '(?:\[redacted\]|sha256:[0-9a-f]{12}|hmac:[0-9a-f]{16}|[^\'"\s]\*{3}@\*{3}(?:\.\w+)?|[^\'"\s]?\*{2,8}[^\'"\s]?)';

    /** A keyword or a name; part of one can be a redacted value. */
    private const BARE_WORD = '(?:\[redacted\]|[\p{L}_])(?:\[redacted\]|[\p{L}\p{N}_])*+';

    /** Neither letters, digits nor quotes: nothing a literal could be made of. */
    private const PUNCTUATION = '[^\p{L}\p{N}\'"`\n]*+';

    /**
     * The lines of a PostgreSQL CONTEXT that only say where it happened. Every
     * other line (the statement, the data it was reading, anything unknown) is cut.
     */
    private const CONTEXT_LINE = '~\A(?:'
        .'PL/pgSQL function (?:inline_code_block|(?:[\p{L}\p{N}_$.\[\]*:]|"[^"\n]*+")++\([\p{L}\p{N}_$ ,."\[\]*:]*+\)) line \d+ (?:at|during) [A-Za-z ,.]++'
        .'|while [a-z ]+ tuple \(\d+,\d+\) (?:of|in) relation "[^"\n]*+"(?: [A-Z][A-Za-z ,.]*+)?'
        .')\z~u';

    /**
     * Where a message repeats the statement, as pattern to replacement, applied
     * in order (after CONTEXT, see CONTEXT_LINE). The patterns follow the
     * English wording of the drivers; values the database names on its own are
     * left to the masking rules.
     */
    private const STATEMENT_TEXT = [
        // PostgreSQL: the line of the statement, with the caret under it.
        '/\RLINE \d+: [^\n]*+(?:\n[ \t]*+\^[ \t]*+)?/' => '',
        // MySQL, MariaDB and SQL Server: near '<a piece of the statement>'. Punctuation alone stays.
        '/\bnear \'(?!(?:'.self::MASKED.'|'.self::PUNCTUATION.')\'(?: at line \d+|\.)[^\']*+\z)(?:.*\'|.*\z)/su' => 'near ?',
        // PostgreSQL and SQLite: near "<a token>". A word or punctuation stays; anything else can be a literal,
        // also one over several lines: cut up to the quote that ends the sentence.
        '/\bnear "(?!(?:'.self::BARE_WORD.'|'.self::MASKED.'|'.self::PUNCTUATION.')"[^"\n]*+(?:\n|\z))'
            .'(?:.*?"(?=\R(?:DETAIL|HINT|CONTEXT): |: syntax error\b|\s*+\z)|.*\z)/su' => 'near ?',
        // SQL Server and SQLite: a string or a token they could not read.
        '/(\bUnclosed quotation mark after the character string )\'(?:.*\'|.*\z)/s' => '$1?',
        '/(\bunrecognized token: )"(?:.*"|.*\z)/s' => '$1?',
    ];

    public function __construct(
        private DynamicConnectionFactory $factory,
        private Masker $masker,
    ) {}

    /**
     * Fail-closed: any failure while redacting or masking — a deleted
     * connection, unreadable rules, PCRE trouble — yields the fixed message
     * instead of the raw text.
     *
     * @param  Collection<int, MaskingRule>|null  $rules  Pre-resolved rules for the connection; resolved here when null.
     */
    public function sanitize(Throwable|string $error, ?Connection $connection, ?Collection $rules = null): string
    {
        if ($connection === null) {
            return self::FALLBACK_MESSAGE;
        }

        try {
            $uncut = $error instanceof Throwable ? $error->getMessage() : $error;
            // A QueryException adds the statement to the driver's message: start from the driver's own.
            $message = $error instanceof QueryException ? $error->getPrevious()?->getMessage() ?? $uncut : $uncut;

            return $this->masker->maskText(
                (string) $this->factory->redactError($this->withoutStatementText($message), $connection),
                $rules ?? $this->masker->rulesFor($connection),
                (string) $this->factory->redactError($uncut, $connection),
            );
        } catch (Throwable $e) {
            Log::error('Masking an error message failed; storing the fixed message instead.', [
                'exception' => $e::class,
            ]);

            return self::FALLBACK_MESSAGE;
        }
    }

    /**
     * Also for messages that are already stored (the backfill command), which is
     * why the statement is found in the text and not only in the exception.
     */
    private function withoutStatementText(string $message): string
    {
        // Laravel's QueryException: "(Connection: x, ..., SQL: <the statement with its bindings>)".
        $message = $this->replace('/\s*\(Connection: [^\n]*?, SQL: .*\z/s', '', mb_scrub($message));
        // PostgreSQL: the text of an inner query.
        $message = $this->replace('/\RQUERY: .*?(?=\RCONTEXT: |\z)/s', '', $message);

        $message = preg_replace_callback(
            '/(\RCONTEXT: ++[ \t]*+)(.*)\z/s',
            function (array $match): string {
                $places = preg_grep(self::CONTEXT_LINE, preg_split('/\R/', $match[2]));

                return $places === [] ? '' : $match[1].implode("\n", $places);
            },
            $message,
        ) ?? throw new RuntimeException('The error message could not be searched for statement text.');

        foreach (self::STATEMENT_TEXT as $pattern => $replacement) {
            $message = $this->replace($pattern, $replacement, $message);
        }

        return $message;
    }

    /**
     * @throws RuntimeException when PCRE fails, so that nothing of the message is stored
     */
    private function replace(string $pattern, string $replacement, string $message): string
    {
        return preg_replace($pattern, $replacement, $message)
            ?? throw new RuntimeException('The error message could not be searched for statement text.');
    }
}
