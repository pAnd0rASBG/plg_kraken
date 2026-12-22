<?php

/**
 * Release helper.
 *
 *   php release.php bump <patch|minor|major> [<tag>]
 *                                              Sets the next version in kraken.xml and prints it.
 *                                              Ignores the given tag, to continue a release that is already tagged
 *   php release.php publish <version> <sha512> Adds the version to manifest.xml, the live update server
 */

const PLATFORM = '(5\.4|6\.[0-9]+)'; // Joomla versions that are offered new releases
const PHP_MIN  = '8.1';
const REPO     = 'https://github.com/pAnd0rASBG/plg_kraken';

$root = dirname(__DIR__, 2);
$fail = function (string $message): never {
    fwrite(STDERR, $message . "\n");
    exit(1);
};

switch ($argv[1] ?? '') {
    case 'bump':
        $tags = preg_grep('/^\d+\.\d+\.\d+$/', explode("\n", (string) shell_exec('git -C ' . escapeshellarg($root) . ' tag')));
        $tags = array_diff($tags, [$argv[3] ?? '']);
        usort($tags, 'version_compare');
        $latest           = end($tags) ?: '0.0.0';
        [$ma, $mi, $pa]   = array_map('intval', explode('.', $latest));
        $next             = match ($argv[2] ?? '') {
            'patch' => "$ma.$mi." . ($pa + 1),
            'minor' => "$ma." . ($mi + 1) . '.0',
            'major' => ($ma + 1) . '.0.0',
            default => $fail('Level must be patch, minor or major'),
        };
        $file = $root . '/kraken.xml';
        $xml  = file_get_contents($file);
        preg_match('#<version>([^<]+)</version>#', $xml, $m) || $fail('No version in kraken.xml');

        if (version_compare($next, $m[1], '<')) {
            $fail("Next version would be $next, but kraken.xml already says $m[1]. Choose a higher level.");
        }

        file_put_contents($file, str_replace($m[0], "<version>$next</version>", $xml));
        echo $next, "\n";
        break;

    case 'publish':
        [, , $version, $hash] = $argv + [2 => '', 3 => ''];
        preg_match('/^\d+\.\d+\.\d+$/', $version) && preg_match('/^[0-9a-f]{128}$/', $hash) || $fail('Usage: publish <version> <sha512>');
        $file = $root . '/manifest.xml';
        $xml  = file_get_contents($file);
        str_contains($xml, "<version>$version</version>") && $fail("$version is already in manifest.xml");
        $repo     = REPO;
        $platform = PLATFORM;
        $php      = PHP_MIN;
        $entry    = <<<XML
            <updates>
            	<update>
            		<name>Kraken Image Optimizer</name>
            		<description>The Kraken image optimizer plugin for Joomla</description>
            		<element>kraken</element>
            		<type>plugin</type>
            		<version>$version</version>
            		<infourl title="Kraken $version">$repo/releases/tag/$version</infourl>
            		<downloads>
            			<downloadurl type="update" format="zip">$repo/releases/download/$version/plg_kraken-$version.zip</downloadurl>
            		</downloads>
            		<sha512>$hash</sha512>
            		<tags>
            			<tag>stable</tag>
            		</tags>
            		<maintainer>Christoph Schafflinger</maintainer>
            		<maintainerurl>https://www.meinweb.cc/</maintainerurl>
            		<targetplatform name="joomla" version="$platform"/>
            		<php_minimum>$php</php_minimum>
            		<client>site</client>
            		<folder>media-action</folder>
            	</update>
            XML;
        $new = preg_replace_callback('/<updates>/', fn () => $entry, $xml, 1);
        simplexml_load_string($new) || $fail('manifest.xml would be invalid');
        file_put_contents($file, $new);
        break;

    default:
        $fail('Usage: release.php bump <level> [<tag>] | publish <version> <sha512>');
}
