<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\View;

/**
 * One item for a client that opens it (2.9.0): its metadata, which fields hold a value and what the person may do.
 * Never a field value and never the file name of the attachment (both leave only through a reveal).
 */
final readonly class VaultItemDetailView
{
    /** Attachment sizes are rounded up to a multiple of this: an exact size would identify a known file. */
    public const SIZE_STEP = 10_240;

    /**
     * @param list<array{name: string, secret: bool, filled: bool}> $fields every field of the item type
     * @param int|null $attachmentBytesRounded null without an attachment
     * @param bool $canReveal whether the type has fields to reveal; the host may still refuse one field
     * @param bool $canOrganise folder and tags
     */
    public function __construct(
        public VaultItemView $item,
        public array $fields,
        public ?int $attachmentBytesRounded,
        public bool $canReveal,
        public bool $canEdit,
        public bool $canOrganise,
        public bool $canTrash,
        public bool $canShare,
    ) {
    }
}
