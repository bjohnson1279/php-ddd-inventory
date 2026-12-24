<?php

declare(strict_types=1);

namespace InventoryApp\Infrastructure\Canonical;

/** Input the schema's report functions refused; the message is safe to show the caller (HTTP 400). */
class ReportValidationException extends \InvalidArgumentException
{
}
