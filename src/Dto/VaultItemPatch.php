<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Dto;

use LogicException;
use Nowo\VaultBundle\Internal\HiddenValues;
use SensitiveParameter;

use function array_key_exists;
use function array_values;
use function is_array;
use function is_string;

/**
 * A partial change of a vault item for a client call (2.9.0). What was not set stays as it is: start with
 * {@see none()} and add only the members to change. Each `with…()` returns a new object.
 *
 * The values are kept outside the properties ({@see HiddenValues}), so no dump, cast or export of the object shows
 * them, and it can be neither cloned nor serialised.
 */
final readonly class VaultItemPatch
{
    private const BAG = 'patch';

    /**
     * @param array<string, mixed> $members
     */
    private function __construct(#[SensitiveParameter] array $members)
    {
        HiddenValues::put($this, [self::BAG => ['members' => $members]]);
    }

    /**
     * Changes nothing.
     */
    public static function none(): self
    {
        return new self([]);
    }

    public function withTitle(#[SensitiveParameter] string $title): self
    {
        return new self(['title' => $title] + $this->members());
    }

    /**
     * @param array<array-key, mixed> $fields payload field name => string, list of strings (`websites`) or null (clears it)
     */
    public function withFields(#[SensitiveParameter] array $fields): self
    {
        return new self(['fields' => $fields] + $this->members());
    }

    /**
     * Moves the item to the folder; null takes it out of its folder.
     */
    public function withFolder(?string $folderId): self
    {
        return new self(['folder' => $folderId] + $this->members());
    }

    /**
     * Replaces the tags.
     *
     * @param array<array-key, string> $tagNames
     */
    public function withTags(#[SensitiveParameter] array $tagNames): self
    {
        return new self(['tags' => array_values($tagNames)] + $this->members());
    }

    /** The new title, or null when it was not set. */
    public function title(): ?string
    {
        $title = $this->members()['title'] ?? null;

        return is_string($title) ? $title : null;
    }

    /**
     * The fields that were set (empty: none).
     *
     * @return array<array-key, mixed>
     */
    public function fields(): array
    {
        $fields = $this->members()['fields'] ?? null;

        return is_array($fields) ? $fields : [];
    }

    /** Whether the folder was set: {@see folderId()} is null for "no folder" and for "not set". */
    public function hasFolder(): bool
    {
        return array_key_exists('folder', $this->members());
    }

    public function folderId(): ?string
    {
        $folderId = $this->members()['folder'] ?? null;

        return is_string($folderId) ? $folderId : null;
    }

    /**
     * The new tags, or null when they were not set.
     *
     * @return list<string>|null
     */
    public function tagNames(): ?array
    {
        /** @var list<string>|null $tags */
        $tags = $this->members()['tags'] ?? null;

        return $tags;
    }

    /**
     * @return array{values: string}
     */
    public function __debugInfo(): array
    {
        return ['values' => '***'];
    }

    /**
     * @return never
     */
    public function __serialize(): array
    {
        throw new LogicException('A vault item patch cannot be serialized.');
    }

    /**
     * @param array<mixed> $data
     */
    public function __unserialize(array $data): void
    {
        throw new LogicException('A vault item patch cannot be unserialized.');
    }

    /**
     * A clone would silently lose its values.
     *
     * @codeCoverageIgnore
     */
    private function __clone()
    {
    }

    /**
     * @return array<string, mixed>
     */
    private function members(): array
    {
        $members = HiddenValues::get($this, self::BAG, 'members');

        return is_array($members) ? $members : [];
    }
}
