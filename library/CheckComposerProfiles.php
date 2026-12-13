<?php
declare(strict_types=1);

namespace Library;

/** CI/maintainer check: generated manifests, fresh locks and advisory changes. */
final class CheckComposerProfiles
{
    private static function matchesLock(array $record, array $locked): bool
    {
        return isset($record['locked_version'], $record['locked_source_reference'], $locked['version'], $locked['source']['reference'])
            && $record['locked_version'] === $locked['version']
            && $record['locked_source_reference'] === $locked['source']['reference'];
    }

    public static function checkAdvisories(array $advisories, array $baseline, array $lock, string $profile): int
    {
        $packages = array_column($lock['packages'], null, 'name');
        $accepted = 0;
        foreach ($advisories as $package => $entries) foreach ($entries as $entry) {
            $id = $entry['advisoryId'];
            if (in_array($id, $baseline['profiles'][$profile]['advisories'][$package] ?? [], true)) continue;
            $review = $baseline['reviews'][$id] ?? [];
            $locked = $packages[$package] ?? [];
            if (($review['assessment'] ?? '') === 'not_applicable_to_locked_version' && ($review['package'] ?? '') === $package &&
                self::matchesLock($review, $locked)) continue;
            // Accepted risks remain unresolved and must be reviewed again on upgrade.
            $risk = $baseline['accepted_risks'][$package] ?? [];
            if (isset($baseline['profiles'][$profile]) && in_array($id, $risk['advisories'] ?? [], true)
                && self::matchesLock($risk, $locked) && ($locked['dist']['reference'] ?? null) === $risk['locked_source_reference']) {
                $accepted++;
                continue;
            }
            throw new \RuntimeException('Unreviewed security advisory: ' . $profile . ' ' . $package . ' ' . $id);
        }
        return $accepted;
    }

    public static function main(string $root, string $composer): void
    {
        require_once __DIR__ . '/GenerateComposerProfiles.php';
        require_once __DIR__ . '/UpdateDependencies.php';
        GenerateComposerProfiles::generate($root, true);
        UpdateDependencies::composerAutoload($composer);
        $baseline = json_decode((string)file_get_contents($root . '/composer.profile-audit.json'), true, 512, JSON_THROW_ON_ERROR);
        foreach (['fpm', 'fpm-php80', 'webman'] as $name) {
            $manifest = $root . '/composer.' . $name . '.json';
            $lock = json_decode((string)file_get_contents($root . '/composer.' . $name . '.lock'), true, 512, JSON_THROW_ON_ERROR);
            if (\Composer\Package\Locker::getContentHash((string)file_get_contents($manifest)) !== $lock['content-hash']) throw new \RuntimeException('Profile lock is stale: ' . $name);
            $pipes = [];
            $env = getenv(); $env['COMPOSER'] = $manifest; $env['COMPOSER_ALLOW_SUPERUSER'] = '1';
            unset($env['COMPOSER_NO_AUDIT']);
            $process = proc_open([PHP_BINARY, $composer, '--no-plugins', '--no-scripts', '--no-interaction', 'audit', '--locked', '--no-dev', '--format=json'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, $env);
            if (!is_resource($process)) throw new \RuntimeException('Cannot run Composer audit');
            fclose($pipes[0]); $out = stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]); fclose($pipes[1]); fclose($pipes[2]); $status = proc_close($process);
            $audit = json_decode($out, true);
            if (!is_array($audit) || !isset($audit['advisories'])) throw new \RuntimeException('Audit did not complete for ' . $name . ': ' . $err);
            $accepted = self::checkAdvisories($audit['advisories'], $baseline, $lock, $name);
            foreach ($audit['abandoned'] ?? [] as $package => $replacement) if (!array_key_exists($package, $baseline['profiles'][$name]['abandoned'])) throw new \RuntimeException('Newly abandoned dependency: ' . $package);
            echo $name, ": lock matches manifest. Unresolved advisories accepted for this exact lock: ", $accepted, "\n";
        }
    }
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    try {
        $composer = realpath($argv[1] ?? dirname(__DIR__) . '/composer.phar');
        if (!is_string($composer)) throw new \RuntimeException('Pass the Composer PHP executable/PHAR');
        CheckComposerProfiles::main(dirname(__DIR__), $composer);
    } catch (\Throwable $e) { fwrite(STDERR, $e->getMessage() . "\n"); exit(1); }
}
