<?php

namespace App\Services\Edge\SelfHeal;

use App\Support\EdgeApplianceLayout;
use Symfony\Component\Process\Process;

/**
 * EDGE 0.9.1 SELF-HEAL — run one Edge artisan command (db-init, bootstrap-pull, recovery-key, health, the integrity probe) as a
 * CHILD of the same code that runs the heal: `php <this runtime>/artisan <command> --no-interaction`. A child gets a fresh
 * database connection (the parent's may point at a mysqld that was just replaced) and a command that calls exit() can never end
 * the heal. Argument arrays only; the appliance env dir is inherited so the child loads the same appliance.env — no secret ever
 * goes on a command line. $extraEnv is for the real-mysqld rehearsal (a throwaway port / database), never used on an appliance.
 */
class EdgeSelfHealStepRunner
{
    public function __construct(private readonly array $extraEnv = [], private readonly ?string $php = null, private readonly ?string $artisan = null)
    {
    }

    /** @return array{0: int, 1: string, 2: string} exit code, stdout, stderr */
    public function artisan(array $args, int $timeoutSeconds = 600): array
    {
        $cmd = array_merge([$this->php ?? PHP_BINARY, $this->artisan ?? base_path('artisan')], $args, ['--no-interaction']);
        $env = $this->extraEnv;
        $envDir = (string) (getenv(EdgeApplianceLayout::ENV_DIR_VAR) ?: '');
        if ($envDir !== '') {
            $env[EdgeApplianceLayout::ENV_DIR_VAR] = $envDir;
        }
        $process = new Process($cmd, dirname($this->artisan ?? base_path('artisan')), $env !== [] ? $env : null, null, $timeoutSeconds);
        try {
            $process->run();
        } catch (\Throwable $e) {
            return [124, $process->getOutput(), 'timed out or failed: ' . mb_substr($e->getMessage(), 0, 200)];
        }

        return [(int) $process->getExitCode(), $process->getOutput(), $process->getErrorOutput()];
    }

    /** The last JSON object an artisan command printed (commands print human lines around their --json document). */
    public static function lastJson(string $out): ?array
    {
        $doc = json_decode(trim($out), true);
        if (is_array($doc)) {
            return $doc;
        }
        // a pretty-printed document: from the last line that is exactly "{" to the end
        $lines = preg_split('/\r?\n/', trim($out)) ?: [];
        for ($i = count($lines) - 1; $i >= 0; $i--) {
            if (str_starts_with(ltrim($lines[$i]), '{')) {
                $doc = json_decode(implode("\n", array_slice($lines, $i)), true);
                if (is_array($doc)) {
                    return $doc;
                }
            }
        }

        return null;
    }
}
