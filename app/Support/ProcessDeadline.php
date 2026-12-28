<?php

namespace App\Support;

use Closure;
use Illuminate\Support\Facades\Log;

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
 * the kernel does not deliver a signal with its default action there (nor the
 * SIGKILL of a child), and taking over the handler would only switch off the
 * one that was in place (the queue worker's job timeout, which does run between
 * two blocking calls).
 *
 * Two forms. run() takes SIGALRM for itself. backstop() leaves it to whoever
 * handles it and is the last resort behind that handler: a child of the process
 * waits and, when the work has still not returned, kills it.
 */
final class ProcessDeadline
{
    /** The child that will end this process, while a backstop() is armed. */
    private static ?int $watchdog = null;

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

    /**
     * Run $work with a deadline that does not take SIGALRM: the handler that is
     * there, and its alarm, stay, so it still acts first whenever PHP gets to
     * run it. Only work that has not returned $seconds later, blocked in a call
     * the handler cannot interrupt, ends the process (SIGKILL). The wait is done
     * by a child of this process, which leaves with it or when the work returns.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @param  int|null  $processId  the id of this process when null; only a test names another
     * @return T
     */
    public static function backstop(int $seconds, Closure $work, ?int $processId = null): mixed
    {
        if ($seconds < 1 || ($processId ?? getmypid()) === 1 || ! function_exists('pcntl_fork') || ! function_exists('posix_kill')) {
            return $work();
        }

        $parent = (int) getmypid();
        $child = @pcntl_fork();

        if ($child === 0) {
            self::watch($parent, $seconds);
        }

        if ($child > 0) {
            self::$watchdog = $child;
        } else {
            Log::warning('Could not start the process that enforces the time limit; the work runs without it.');
        }

        try {
            return $work();
        } finally {
            self::disarm();
        }
    }

    /**
     * Call the backstop() off before its work returns: for a handler that has
     * taken over and is recording the outcome, which must not be cut short.
     */
    public static function disarm(): void
    {
        if (self::$watchdog === null) {
            return;
        }

        posix_kill(self::$watchdog, SIGKILL);

        // Reaped, so that no zombie stays behind a long running worker.
        while (pcntl_waitpid(self::$watchdog, $status) === -1 && pcntl_get_last_error() === PCNTL_EINTR) {
            continue;
        }

        self::$watchdog = null;
    }

    /** The whole life of the backstop() child. */
    private static function watch(int $parent, int $seconds): never
    {
        // The handlers inherited from the parent are not to run here.
        pcntl_async_signals(false);

        // A worker asked to stop still finishes its job, so the limit of that
        // job has to stay: a stop request must not end the wait.
        foreach ([SIGTERM, SIGINT, SIGHUP, SIGQUIT] as $signal) {
            pcntl_signal($signal, SIG_IGN);
        }

        $end = hrtime(true) + $seconds * 1_000_000_000;

        // A parent that is gone needs no watching, and its id may be reused.
        while (($left = $end - hrtime(true)) > 0 && posix_getppid() === $parent) {
            usleep((int) min(500_000, intdiv($left, 1000) + 1));
        }

        if (posix_getppid() === $parent) {
            posix_kill($parent, SIGKILL);
        }

        // Not a plain exit(): destructors and shutdown functions would speak on
        // the connections this child shares with its parent.
        posix_kill((int) getmypid(), SIGKILL);

        exit(1);
    }
}
