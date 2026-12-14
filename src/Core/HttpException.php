<?php
declare(strict_types=1);

namespace App\Core;

class HttpException extends \RuntimeException
{
    public function __construct(
        public readonly int $status,
        string $message,
        public readonly array $extra = []
    ) {
        parent::__construct($message, $status);
    }

    public static function notFound(string $what = 'Resource'): self
    {
        return new self(404, "$what not found.");
    }

    public static function forbidden(string $msg = 'You do not have permission to do that.'): self
    {
        return new self(403, $msg);
    }

    /** Optimistic-locking conflict: someone else saved first. */
    public static function conflict(array $current): self
    {
        return new self(409, 'This item was changed by someone else.', ['current' => $current]);
    }
}
