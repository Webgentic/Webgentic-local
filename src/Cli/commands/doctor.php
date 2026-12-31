<?php

/**
 * `wgl doctor`: check the install, or gather a report of it.
 *
 * Part of the command line: bin/wgl loads this file.
 */

declare(strict_types=1);

use Webgentic\Local\App;
use Webgentic\Local\Cli\Bundle;
use Webgentic\Local\Cli\Doctor;
use Webgentic\Local\Cli\InstallRecord;
use Webgentic\Local\Cli\RootFacts;
use Webgentic\Local\Support\Config;

// ---------------------------------------------------------------------------- doctor --

function cmdDoctor(string $configPath): int
{
    $findings = Doctor::run($configPath);
    $failed = 0;
    $warned = 0;

    line('');

    foreach ($findings as $finding) {
        $marker = match ($finding['severity']) {
            Doctor::OK => '  ok  ',
            Doctor::WARN => ' warn ',
            default => ' FAIL ',
        };

        // On a narrow terminal what follows lines up under the detail, not under the mark.
        line('[' . $marker . '] ' . str_pad($finding['check'], 24) . ' ' . $finding['detail'], 34);

        if ($finding['remedy'] !== '') {
            line('                                  -> ' . $finding['remedy']);
        }

        if ($finding['severity'] === Doctor::FAIL) {
            $failed++;
        } elseif ($finding['severity'] === Doctor::WARN) {
            $warned++;
        }
    }

    line('');
    line(sprintf(
        '%d checks: %d ok, %d warnings, %d failures.',
        count($findings),
        count($findings) - $failed - $warned,
        $warned,
        $failed
    ));
    line('');

    // Exit 1 on a failure so this can be the last line of an install script and of CI.
    return $failed > 0 ? 1 : 0;
}

/** For `doctor --bundle` run as root: prints what the service's user reads for it. */
function cmdDoctorKept(string $configPath): int
{
    line((string) json_encode(Bundle::kept(Config::fromFile($configPath)), JSON_INVALID_UTF8_SUBSTITUTE));

    return 0;
}

/**
 * `doctor --bundle [file]`: a text file with the doctor's results and the facts a developer needs,
 * with secrets, paths, host names, email addresses and IP addresses removed. `-` prints it.
 *
 * @param array<string|int, string|bool> $options
 */
function cmdDoctorBundle(array $options, string $configPath, string $repoRoot): int
{
    $target = $options['bundle'] === true ? (string) ($options[0] ?? '') : (string) $options['bundle'];
    $kept = null;

    if (RootFacts::isRoot()) {
        $agent = RootFacts::agent(dirname($configPath), InstallRecord::read(dirname($configPath)));
        $kept = static fn (): array => Bundle::keptBy($agent, $repoRoot, $configPath);
    }

    $written = Bundle::write($configPath, $repoRoot, App::VERSION, $target === '' ? null : $target, null, null, $kept);

    if ($written !== '-') {
        line('Wrote ' . $written . ' (mode 0600).');
        line('Read it through, then attach it to your bug report.');
    }

    return 0;
}
