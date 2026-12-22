<?php

declare(strict_types=1);

use Isolated\Symfony\Component\Finder\Finder;

// You can do your own things here, e.g. collecting symbols to expose dynamically
// or files to exclude.
// However beware that this file is executed by PHP-Scoper, hence if you are using
// the PHAR it will be loaded by the PHAR. So it is highly recommended to avoid
// to auto-load any code here: it can result in a conflict or even corrupt
// the PHP-Scoper analysis.

// Example of collecting files to include in the scoped build but to not scope
// leveraging the isolated finder.
$excludedFiles = array_map(
    static fn (SplFileInfo $fileInfo) => $fileInfo->getPathName(),
    iterator_to_array(
        Finder::create()->files()->in('../vendor/tpay-com'),
        false,
    ),
);

// tpay-openapi-php is shipped unprefixed in vendor/, but the libraries it uses are prefixed and removed from vendor/
// by the release workflow. Every reference to them in the SDK sources is rewritten to the prefixed name.
// Idempotent: an already prefixed name is left untouched.
$sdkSources = __DIR__.'/../vendor/tpay-com/tpay-openapi-php/src';

if (is_dir($sdkSources)) {
    $sdkFiles = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($sdkSources, FilesystemIterator::SKIP_DOTS));

    foreach ($sdkFiles as $sdkFile) {
        if (!$sdkFile->isFile() || 'php' !== $sdkFile->getExtension()) {
            continue;
        }

        $content = file_get_contents($sdkFile->getPathname());

        // psr/log, psr/cache, psr/simple-cache, psr/http-client, psr/http-factory, psr/http-message
        $changed = preg_replace('/(?<![A-Za-z0-9_\\\\])(\\\\?)Psr(?=\\\\)/', '$1Tpay\\\\Vendor\\\\Psr', $content);

        if (preg_match('#/Utilities/phpseclib/(Crypt/RSA|File/X509)\.php$#', str_replace('\\', '/', $sdkFile->getPathname()))) {
            $changed = str_replace("'phpseclib3\\", "'Tpay\Vendor\phpseclib3\\", $changed);
            $changed = str_replace(" \phpseclib3\\", " \Tpay\Vendor\phpseclib3\\", $changed);
            $changed = str_replace("'phpseclib\\", "'Tpay\Vendor\phpseclib\\", $changed);
            $changed = str_replace(" \phpseclib\\", " \Tpay\Vendor\phpseclib\\", $changed);
        }

        if (null !== $changed && $changed !== $content) {
            file_put_contents($sdkFile->getPathname(), $changed);
        }
    }
}

return [
    // The prefix configuration. If a non-null value is used, a random prefix
    // will be generated instead.
    //
    // For more see: https://github.com/humbug/php-scoper/blob/master/docs/configuration.md#prefix
    'prefix' => 'Tpay\\Vendor',

    // The base output directory for the prefixed files.
    // This will be overridden by the 'output-dir' command line option if present.
    'output-dir' => '../vendor_prefixed',

    // By default when running php-scoper add-prefix, it will prefix all relevant code found in the current working
    // directory. You can however define which files should be scoped by defining a collection of Finders in the
    // following configuration key.
    //
    // This configuration entry is completely ignored when using Box.
    //
    // For more see: https://github.com/humbug/php-scoper/blob/master/docs/configuration.md#finders-and-paths
    'finders' => [
        Finder::create()->files()->in('../vendor/composer')->name(['*.php', 'LICENSE', 'composer.json'])->notName('autoload_*.php'),
        Finder::create()->files()->in('../vendor/paragonie')->name(['*.php', 'LICENSE', 'composer.json'])->notName('build_phar.php'),
        Finder::create()->files()->in('../vendor/phpseclib')->name(['*.php', 'LICENSE', 'composer.json']),
        Finder::create()->files()->in('../vendor/psr')->exclude('Test')->name(['*.php', 'LICENSE', 'composer.json']),
    ],

    // List of excluded files, i.e. files for which the content will be left untouched.
    // Paths are relative to the configuration file unless if they are already absolute
    //
    // For more see: https://github.com/humbug/php-scoper/blob/master/docs/configuration.md#patchers
    'exclude-files' => [
        // 'src/an-excluded-file.php',
        //        ...$excludedFiles,
    ],

    // PHP version (e.g. `'7.2'`) in which the PHP parser and printer will be configured into. This will affect what
    // level of code it will understand and how the code will be printed.
    // If none (or `null`) is configured, then the host version will be used.
    'php-version' => null,

    // When scoping PHP files, there will be scenarios where some of the code being scoped indirectly references the
    // original namespace. These will include, for example, strings or string manipulations. PHP-Scoper has limited
    // support for prefixing such strings. To circumvent that, you can define patchers to manipulate the file to your
    // heart contents.
    //
    // For more see: https://github.com/humbug/php-scoper/blob/master/docs/configuration.md#patchers
    'patchers' => [
        // phpseclib class names kept in strings
        static function (string $filePath, string $prefix, string $contents): string {
            if (strpos($contents, '\'phpseclib3\\')) {
                return preg_replace("%'phpseclib3%", "'\Tpay\Vendor\phpseclib3", $contents);
            }

            if (strpos($contents, '\'\\phpseclib3')) {
                return str_replace("'\phpseclib3", "'\Tpay\Vendor\phpseclib3", $contents);
            }

            return $contents;
        },
        // PHP-Scoper prints an attribute of a parameter in the line of the parameter:
        //     function encode(#[SensitiveParameter] string $binString)
        // On PHP < 8.0 "#[" starts a comment that hides the rest of that line, so the file does not parse.
        // An attribute followed by code in the same line is moved to a line of its own, which is valid on PHP 7 and 8.
        // The 'php-version' option does not change how php-scoper 0.18 prints attributes.
        static function (string $filePath, string $prefix, string $contents): string {
            if ('.php' !== substr($filePath, -4) || !defined('T_ATTRIBUTE') || false === strpos($contents, '#[')) {
                return $contents;
            }

            $tokens = token_get_all($contents);
            $count = count($tokens);
            $output = '';
            $depth = 0;

            for ($i = 0; $i < $count; $i++) {
                $token = $tokens[$i];
                $text = is_array($token) ? $token[1] : $token;
                $output .= $text;

                if (0 === $depth) {
                    $depth = is_array($token) && T_ATTRIBUTE === $token[0] ? 1 : 0;

                    continue;
                }
                if ('[' === $text) {
                    $depth++;

                    continue;
                }
                if (']' !== $text || 0 !== --$depth || $i + 1 === $count) {
                    continue;
                }

                // the attribute group ends here
                $next = $tokens[$i + 1];
                $isWhitespace = is_array($next) && T_WHITESPACE === $next[0];
                if ($isWhitespace && false !== strpos($next[1], "\n")) {
                    continue;
                }

                $lineStart = strrpos($output, "\n");
                $line = false === $lineStart ? $output : substr($output, $lineStart + 1);
                $output .= "\n".substr($line, 0, strspn($line, " \t")).'    ';
                if ($isWhitespace) {
                    $i++;
                }
            }

            return $output;
        },
    ],

    // List of symbols to consider internal i.e. to leave untouched.
    //
    // For more information see: https://github.com/humbug/php-scoper/blob/master/docs/configuration.md#excluded-symbols
    'exclude-namespaces' => [
        // 'Acme\Foo'                     // The Acme\Foo namespace (and sub-namespaces)
        // '~^PHPUnit\\\\Framework$~',    // The whole namespace PHPUnit\Framework (but not sub-namespaces)
        // '~^$~',                        // The root namespace only
        // '',                            // Any namespace
    ],
    'exclude-classes' => [
        // 'ReflectionClassConstant',
    ],
    'exclude-functions' => [
        // 'mb_str_split',
    ],
    'exclude-constants' => [
        // 'STDIN',
    ],

    // List of symbols to expose.
    //
    // For more information see: https://github.com/humbug/php-scoper/blob/master/docs/configuration.md#exposed-symbols
    'expose-global-constants' => true,
    'expose-global-classes' => true,
    'expose-global-functions' => true,
    'expose-namespaces' => [
        // 'Acme\Foo'                     // The Acme\Foo namespace (and sub-namespaces)
        // '~^PHPUnit\\\\Framework$~',    // The whole namespace PHPUnit\Framework (but not sub-namespaces)
        // '~^$~',                        // The root namespace only
        // '',                            // Any namespace
    ],
    'expose-classes' => [],
    'expose-functions' => [],
    'expose-constants' => [],
];
