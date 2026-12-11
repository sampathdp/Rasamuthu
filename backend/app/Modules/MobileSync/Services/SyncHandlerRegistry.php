<?php

namespace App\Modules\MobileSync\Services;

use App\Modules\MobileSync\Contracts\SyncHandler;

class SyncHandlerRegistry
{
    /** @var array<string, SyncHandler> */
    private array $handlers = [];

    /**
     * @param  iterable<SyncHandler>  $handlers
     */
    public function __construct(iterable $handlers)
    {
        foreach ($handlers as $handler) {
            $this->handlers[$handler->type()] = $handler;
        }
    }

    public function get(string $type): ?SyncHandler
    {
        return $this->handlers[$type] ?? null;
    }

    /** @return list<string> */
    public function types(): array
    {
        return array_keys($this->handlers);
    }
}
