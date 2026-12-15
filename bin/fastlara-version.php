<?php

// Run after syncing Laravel. Git tags carry the FastLara revision; the
// application and Composer replacements retain the upstream version.
$root = dirname(__DIR__);
$application = file_get_contents($root.'/src/Illuminate/Foundation/Application.php');

if (! preg_match("/const VERSION = '([0-9]+\\.[0-9]+\\.[0-9]+)';/", $application, $matches)) {
    throw new RuntimeException('Expected a stable Laravel version in Application.php.');
}

$base = $matches[1];
$path = $root.'/composer.json';
$manifest = json_decode(file_get_contents($path), false, flags: JSON_THROW_ON_ERROR);

if ($manifest->name !== 'fastlara/framework' || ! isset($manifest->replace->{'laravel/framework'})) {
    throw new RuntimeException('Missing FastLara framework replacements.');
}

$next = ($argv[1] ?? null) === '--next';
$check = $next || ($argv[1] ?? null) === '--check';
$tag = $argv[2] ?? null;

if ((! $check && $argc > 1) || ($next && $argc > 2) || $argc > 3) {
    throw new InvalidArgumentException('Usage: php bin/fastlara-version.php [--check [tag] | --next]');
}

if ($tag !== null && ! preg_match('/\Av?'.preg_quote($base, '/').'(?:\.[1-9][0-9]*)?\z/', $tag)) {
    throw new InvalidArgumentException("Expected v{$base} or v{$base}.N (positive revision).");
}

foreach ($manifest->replace as $package => $version) {
    if ($package !== 'laravel/framework' && ! str_starts_with($package, 'illuminate/')) {
        continue;
    }

    if ($check && $version !== $base) {
        throw new RuntimeException("Expected {$package} to replace {$base}. Run php bin/fastlara-version.php.");
    }

    $manifest->replace->{$package} = $base;
}

if ($next) {
    // Only revisions of the current upstream version participate.
    exec('git -C '.escapeshellarg($root).' tag --list '.escapeshellarg("v{$base}*"), $tags, $status);

    if ($status !== 0) {
        throw new RuntimeException('Cannot read Git tags.');
    }

    $revision = 0;

    foreach ($tags as $existing) {
        if (preg_match('/\Av'.preg_quote($base, '/').'(?:\.([1-9][0-9]*))?\z/', $existing, $match)) {
            $revision = max($revision, (int) ($match[1] ?? 0) + 1);
        }
    }

    echo "v{$base}".($revision ? ".{$revision}" : '')."\n";

    exit(0);
}

if (! $check) {
    $json = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

    if (file_put_contents($path, $json."\n") === false) {
        throw new RuntimeException('Could not update composer.json.');
    }
}

echo "Laravel compatibility: {$base}\n";
