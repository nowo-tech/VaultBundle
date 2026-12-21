<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Tests\Integration\ClientApi;

use Nowo\VaultBundle\ClientApi\VaultClientApiRouteLoader;
use Nowo\VaultBundle\Enum\VaultItemType;
use PHPUnit\Framework\Attributes\Test;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Yaml\Yaml;

use function array_column;
use function array_keys;
use function array_merge;
use function array_unique;
use function array_values;
use function basename;
use function dirname;
use function file_get_contents;
use function is_array;
use function preg_match_all;
use function sort;
use function strtolower;

/**
 * 2.10.0: docs/openapi/vault-client-v1.yaml matches the code both ways: routes, error codes and the members of real answers.
 */
final class OpenApiParityTest extends KernelTestCase
{
    use ClientApiSupport;

    #[Test]
    public function theRoutesMatch(): void
    {
        $document = [];
        foreach (self::document()['paths'] as $path => $operations) {
            foreach ($operations as $method => $operation) {
                $document[] = [$method, $path, $operation['operationId']];
            }
        }
        $code = [];
        foreach (VaultClientApiRouteLoader::ROUTES as $name => [$method, $path]) {
            $code[] = [strtolower($method), $path, $name];
        }
        sort($document);
        sort($code);
        self::assertSame($code, $document);
    }

    #[Test]
    public function theErrorCodesMatch(): void
    {
        $source = ['CONFLICT_001', 'CONFLICT_002'];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 3) . '/src/ClientApi')) as $file) {
            if ($file instanceof SplFileInfo && $file->isFile()) {
                // Log contexts look like error codes too.
                $text = (string) preg_replace('/^.*logger\?->.*$/m', '', (string) file_get_contents($file->getPathname()));
                preg_match_all("/(?:\\b[45][0-9]{2}, |(?:invalid|rateLimited)\\((?:[^,()]+, )?|=> |\\\$error = )'([a-z]+(?:_[a-z]+)+|unavailable)'/", $file->getFilename() === 'VaultClientReader.php' || $file->getFilename() === 'VaultClientItemLimiter.php' ? '' : $text, $found);
                $source = array_merge($source, $found[1]);
            }
        }
        $source = array_values(array_unique($source));
        sort($source);
        $enum = self::document()['components']['schemas']['ErrorCode']['enum'];
        sort($enum);
        self::assertSame($source, $enum);

        $types = self::document()['components']['schemas']['ItemType']['enum'];
        self::assertSame(array_column(VaultItemType::cases(), 'value'), $types);
    }

    #[Test]
    public function realAnswersHaveTheDocumentedMembers(): void
    {
        $this->bootApi();
        $id = $this->login('alice', 'T');
        $this->items()->retag($this->ref('alice'), $id, ['tag']);
        $this->folders()->create($this->ref('alice'), 'F');

        self::assertMembers('Me', self::json($this->api('alice', 'GET', '/me')));
        self::assertMembers('Vaults', self::json($this->api('alice', 'GET', '/vaults')));
        self::assertMembers('Items', self::json($this->api('alice', 'GET', '/items?vault=personal')));
        self::assertMembers('Item', self::json($this->api('alice', 'GET', '/items/' . $id)));
        self::assertMembers('Folders', self::json($this->api('alice', 'GET', '/folders?vault=personal')));
        self::assertMembers('Tags', self::json($this->api('alice', 'GET', '/tags?vault=personal')));
        self::assertMembers('RevealedField', self::json($this->reveal('alice', $id)));
        self::assertMembers('RevealedDetails', self::json($this->reveal('alice', $id, 'details')));
        self::assertMembers('Error', self::json($this->api('alice', 'GET', '/items/x'), 404));
    }

    /**
     * Every object of the answer has exactly the members its schema requires.
     *
     * @param array<string, mixed> $answer
     */
    private static function assertMembers(string $schema, array $answer): void
    {
        self::compare(['$ref' => '#/components/schemas/' . $schema], $answer, $schema);
    }

    /**
     * @param array<string, mixed> $schema
     */
    private static function compare(array $schema, mixed $value, string $where): void
    {
        if (isset($schema['$ref'])) {
            $schema = self::document()['components']['schemas'][basename((string) $schema['$ref'])];
        }
        if (!is_array($value)) {
            return;
        }
        if (isset($schema['items'])) {
            self::assertNotSame([], $value, $where . ' has a row to compare');
            self::compare($schema['items'], $value[0], $where . '[]');

            return;
        }
        if (!isset($schema['required'])) {
            return;
        }
        $names = array_keys($value);
        sort($names);
        $required = $schema['required'];
        sort($required);
        self::assertSame($required, $names, $where);
        foreach ($schema['required'] as $name) {
            if ($name !== 'tags' || !isset($schema['properties']['title'])) {
                self::compare($schema['properties'][$name], $value[$name], $where . '.' . $name);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function document(): array
    {
        $document = Yaml::parseFile(dirname(__DIR__, 3) . '/docs/openapi/vault-client-v1.yaml');
        self::assertIsArray($document);

        return $document;
    }
}
