<?php

namespace Tests\Feature\Cache\Concerns;

use Illuminate\Cache\ArrayStore;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Store;

class CountingArrayStore implements LockProvider, Store
{
    public array $calls = [];

    private ArrayStore $store;

    public function __construct()
    {
        $this->store = new ArrayStore;
    }

    public function get($key)
    {
        $this->record('get');

        return $this->store->get($key);
    }

    public function many(array $keys)
    {
        $this->record('many');

        return $this->store->many($keys);
    }

    public function put($key, $value, $seconds)
    {
        $this->record('put');

        return $this->store->put($key, $value, $seconds);
    }

    public function putMany(array $values, $seconds)
    {
        $this->record('putMany');

        return $this->store->putMany($values, $seconds);
    }

    public function increment($key, $value = 1)
    {
        $this->record('increment');

        return $this->store->increment($key, $value);
    }

    public function decrement($key, $value = 1)
    {
        $this->record('decrement');

        return $this->store->decrement($key, $value);
    }

    public function forever($key, $value)
    {
        $this->record('forever');

        return $this->store->forever($key, $value);
    }

    public function forget($key)
    {
        $this->record('forget');

        return $this->store->forget($key);
    }

    public function flush()
    {
        $this->record('flush');

        return $this->store->flush();
    }

    public function getPrefix()
    {
        return $this->store->getPrefix();
    }

    public function lock($name, $seconds = 0, $owner = null): Lock
    {
        return $this->store->lock($name, $seconds, $owner);
    }

    public function restoreLock($name, $owner): Lock
    {
        return $this->store->restoreLock($name, $owner);
    }

    private function record(string $method): void
    {
        $this->calls[$method] = ($this->calls[$method] ?? 0) + 1;
    }
}
