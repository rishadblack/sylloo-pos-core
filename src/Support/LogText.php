<?php

namespace Rishadblack\SyllooPosCore\Support;

use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use Rishadblack\SyllooPosCore\Services\TillDiagnosis;
use RuntimeException;
use Throwable;

/**
 * What the sync may write to a log file (speed-security-updates-plan.md 3.4): the reason in short, never a customer, a
 * token or a whole record. A failed query names the database's reason, not the values it was given.
 */
class LogText
{
    public const MAX_LENGTH = 300;

    public static function reason(Throwable $exception): string
    {
        $message = $exception instanceof QueryException
            ? 'Database: '.($exception->getPrevious()?->getMessage() ?? 'the query failed')
            : $exception->getMessage();

        return Str::limit(trim(TillDiagnosis::scrub($message)), self::MAX_LENGTH);
    }

    /**
     * Where it went wrong, for the log's context instead of the exception itself (its text holds the values).
     *
     * @return array{exception: class-string<Throwable>, at: string}
     */
    public static function where(Throwable $exception): array
    {
        return ['exception' => $exception::class, 'at' => basename($exception->getFile()).':'.$exception->getLine()];
    }

    /**
     * The exception a job may fail with: Laravel writes it to the log and to `failed_jobs` as it is, so a failed query
     * is replaced by its reason. Any other exception stays.
     */
    public static function withoutValues(Throwable $exception, string $what): Throwable
    {
        return $exception instanceof QueryException ? new RuntimeException($what.': '.self::reason($exception)) : $exception;
    }
}
