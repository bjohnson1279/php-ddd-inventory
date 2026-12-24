<?php

declare(strict_types=1);

namespace InventoryApp\Infrastructure\Http;

/** A download: the content is sent as it is instead of being JSON-encoded. */
class FileResponse extends Response
{
    public function __construct(private string $content, private string $contentType, private string $filename)
    {
        parent::__construct(null, 200);
    }

    public function getContent(): string
    {
        return $this->content;
    }

    /** @return array<string, string> */
    public function getHeaders(): array
    {
        return [
            'Content-Type' => $this->contentType,
            'Content-Disposition' => "attachment; filename=\"{$this->filename}\"",
            'Cache-Control' => 'private, no-store',
        ];
    }
}
