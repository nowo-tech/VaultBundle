<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Tests\App\TimeTrack;

use Nowo\VaultBundle\ClientApi\Contract\VaultClientPrincipalResolverInterface;
use RuntimeException;
use Symfony\Component\Yaml\Yaml;

use function class_exists;
use function dirname;
use function file_get_contents;
use function file_put_contents;
use function hash;
use function is_array;
use function is_dir;
use function mkdir;
use function preg_match;

/**
 * The TimeTrackBundle example of docs/USAGE.md, as it stands there: the class is loaded, not copied, so the
 * documentation cannot drift from what the test proves.
 */
final class DocumentedExample
{
    /** The class of the example, in a namespace of the test application. */
    public const RESOLVER = __NAMESPACE__ . '\Documented\ClientPrincipals';

    /**
     * Declares the class once per process.
     *
     * @return class-string<VaultClientPrincipalResolverInterface>
     */
    public static function load(string $directory): string
    {
        $code = "<?php\n\ndeclare(strict_types=1);\n\nnamespace " . __NAMESPACE__ . "\\Documented;\n\n" . self::block('php', 'final readonly class ClientPrincipals');
        if (!class_exists(self::RESOLVER, false)) {
            if (!is_dir($directory)) {
                mkdir($directory, 0o777, true);
            }
            $file = $directory . '/ClientPrincipals-' . hash('xxh128', $code) . '.php';
            file_put_contents($file, $code);
            require_once $file;
        }

        /** @var class-string<VaultClientPrincipalResolverInterface> $class */
        $class = self::RESOLVER;

        return $class;
    }

    /**
     * The scope families of the documented configuration.
     *
     * @return array<string, mixed>
     */
    public static function scopeFamilies(): array
    {
        $config   = Yaml::parse(self::block('yaml', 'scope_families:'));
        $families = is_array($config) ? $config['nowo_time_track']['client_api']['device_flow']['scope_families'] ?? null : null;

        return is_array($families) ? $families : throw new RuntimeException('The documented configuration has no scope families.');
    }

    private static function block(string $language, string $marker): string
    {
        $usage = (string) file_get_contents(dirname(__DIR__, 3) . '/docs/USAGE.md');
        if (preg_match('/^```' . $language . '\n((?:(?!```).*\n)*?.*' . $marker . '(?:(?!```).*\n)+)```$/m', $usage, $match) !== 1) {
            throw new RuntimeException('docs/USAGE.md has no ' . $language . ' block with "' . $marker . '".');
        }

        return $match[1];
    }
}
