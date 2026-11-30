<?php

namespace App\Services\Cache;

use Illuminate\Cache\DatabaseStore;
use Illuminate\Database\SQLiteConnection;

final class SqliteRateLimitStore extends DatabaseStore
{
    public function increment($key, $value = 1)
    {
        // A SQLite deferred transaction cannot wait when upgrading its read
        // lock to a write lock. Acquire writer access before reading the count.
        // The normal DatabaseStore handles the counter format and expiry.
        if (! $this->connection instanceof SQLiteConnection) {
            return parent::increment($key, $value);
        }

        return $this->connection->transaction(function () use ($key, $value) {
            $this->table()->where('key', $this->prefix.$key)->update([
                'value' => $this->connection->raw('"value"'),
            ]);

            return parent::increment($key, $value);
        }, 3);
    }
}
