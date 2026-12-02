<?php

namespace App\Concerns;

use LogicException;

/**
 * For models stored in the company's central identity database (the "central_id" connection).
 *
 * This application may only READ that database. While the connection's "read_only" option is on
 * (always, outside tests), saving, deleting or restoring a model throws instead of writing.
 */
trait ReadsCentralIdentity
{
    public static function bootReadsCentralIdentity(): void
    {
        foreach (['saving', 'deleting', 'restoring'] as $event) {
            static::registerModelEvent($event, function (): void {
                if (config('database.connections.central_id.read_only', true)) {
                    throw new LogicException('The central identity database (central_id) is read-only for this application.');
                }
            });
        }
    }

    public function getConnectionName(): string
    {
        return 'central_id';
    }
}
