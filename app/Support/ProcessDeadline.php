<?php

namespace App\Support;

use Closure;

/**
 * Ends this process if a piece of work has not returned after some seconds.
 *
 * A frozen database server accepts the connection and answers nothing.
 * pdo_pgsql waits for such an answer without limit, mysqlnd does so during the
 * handshake, no server side timeout runs on a server that is frozen, and PHP
 * runs a signal handler of its own only after the blocked call has returned.
 * SIGALRM with its default action needs no PHP: the kernel ends the process,
 * blocked call and all, and closes its connections.
 *
 * So this is only for a process that may be lost (a queue worker or a command
 * that something restarts), never for a web request. It needs pcntl, without
 * which the work just runs. The work also just runs on PID 1 of a container:
 * the kernel does not deliver a signal with its default action there, and
 * taking over the handler would only switch off the one that was in place (the
 * queue worker's job timeout, which does run between two blocking calls).
 */
final class ProcessDeadline
{
    /**
     * Run $work with a deadline. The SIGALRM handler and what was left of an
     * alarm that was already set (the queue worker's job timeout) are put back
     * when the work returns or throws.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @param  int|null  $processId  the id of this process when null; only a test names another
     * @return T
     */
    public static function run(int $seconds, Closure $work, ?int $processId = null): mixed
    {
        if ($seconds < 1 || ! function_exists('pcntl_alarm') || ($processId ?? getmypid()) === 1) {
            return $work();
        }

        $handler = pcntl_signal_get_handler(SIGALRM);
        pcntl_signal(SIGALRM, SIG_DFL);
        $remaining = pcntl_alarm($seconds);
        $startedAt = hrtime(true);

        try {
            return $work();
        } finally {
            pcntl_alarm(0);
            pcntl_signal(SIGALRM, $handler);

            if ($remaining > 0) {
                // At least a second: an alarm of zero would cancel it instead.
                pcntl_alarm(max(1, $remaining - intdiv(hrtime(true) - $startedAt, 1_000_000_000)));
            }
        }
    }
}
