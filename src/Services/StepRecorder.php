<?php

namespace Rishadblack\SyllooPosCore\Services;

use Illuminate\Support\Facades\File;
use Throwable;

/**
 * The last steps on this till, for the diagnosis Sylloo support reads ({@see TillDiagnosis}): which screen opened, which
 * action was pressed, what was printed or refused, connection changes and the ERP's commands. Names from the code and
 * outcomes only: never an argument, a typed text, a PIN, a customer, a card or an amount, so anything that does not look
 * like a name in the code is written as `?` ({@see self::name()}). Kept in one small file, so it survives a restart; a
 * fresh start removes it ({@see LocalDataReset}). Recording never breaks or slows a sale: a failure is swallowed.
 */
class StepRecorder
{
    public const FILE = 'app/till-steps.log';

    /** The steps a report shows. */
    public const STEPS = 100;

    /** The file is cut back to its last {@see self::STEPS} steps once it is larger than this. */
    public const MAX_BYTES = 48 * 1024;

    public const APP = 'app';

    public const SCREEN = 'screen';

    public const ACTION = 'action';

    public const NOTICE = 'notice';

    public const PRINT = 'print';

    public const CONNECTION = 'connection';

    public const COMMAND = 'command';

    public const KINDS = [self::APP, self::SCREEN, self::ACTION, self::NOTICE, self::PRINT, self::CONNECTION, self::COMMAND];

    public static function record(string $kind, string $name, ?string $outcome = null): void
    {
        try {
            if (! in_array($kind, self::KINDS, true)) {
                return;
            }

            $path = self::path();
            $step = ['at' => now()->format('Y-m-d H:i:s'), 'kind' => $kind, 'name' => self::name($name)];

            if ($outcome !== null) {
                $step['outcome'] = self::name($outcome);
            }

            if (@file_put_contents($path, json_encode($step)."\n", FILE_APPEND | LOCK_EX) === false) {
                return;
            }

            clearstatcache(true, $path);

            if ((int) @filesize($path) > self::MAX_BYTES) {
                @file_put_contents($path, implode("\n", array_slice(self::rows(), -self::STEPS))."\n", LOCK_EX);
            }
        } catch (Throwable) {
            // A step that could not be written is not worth a word to the cashier, or a line in the log.
        }
    }

    /**
     * The last steps, oldest first.
     *
     * @return list<array{at: string, kind: string, name: string, outcome?: string}>
     */
    public static function steps(int $limit = self::STEPS): array
    {
        $steps = [];

        foreach (array_slice(self::rows(), -$limit) as $row) {
            $step = json_decode($row, true);

            if (is_array($step) && is_string($step['at'] ?? null) && is_string($step['name'] ?? null) && in_array($step['kind'] ?? null, self::KINDS, true)) {
                $steps[] = $step;
            }
        }

        return $steps;
    }

    public static function forget(): void
    {
        rescue(fn () => File::delete(self::path()), report: false);
    }

    /**
     * A name as the code writes it (a method, a route, a state): one word that starts with a letter. A text, a number or
     * a sentence is not one, and a long row of digits inside a name is taken out.
     */
    public static function name(string $name): string
    {
        if (preg_match('#\A[A-Za-z_][A-Za-z0-9_.:/-]{0,59}\z#', $name) !== 1) {
            return '?';
        }

        return (string) preg_replace('/\d{4,}/', '#', $name);
    }

    protected static function path(): string
    {
        return storage_path(self::FILE);
    }

    /**
     * @return list<string>
     */
    protected static function rows(): array
    {
        $text = is_file(self::path()) ? (string) @file_get_contents(self::path()) : '';

        return array_values(array_filter(explode("\n", $text), fn (string $row) => $row !== ''));
    }
}
