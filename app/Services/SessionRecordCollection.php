<?php

namespace App\Services;

use Illuminate\Contracts\Session\Session;
use InvalidArgumentException;

/**
 * Base for mock stores that keep a keyed collection of records in the session.
 *
 * The collection is seeded on first read and new records get the next
 * identifier in sequence, e.g. VH-006.
 *
 * @template TStored of array<string, mixed>
 */
abstract class SessionRecordCollection
{
    public function __construct(protected Session $session) {}

    /**
     * The session key the records are stored under.
     */
    abstract protected function sessionKey(): string;

    /**
     * The prefix for generated identifiers, e.g. "VH".
     */
    abstract protected function identifierPrefix(): string;

    /**
     * The records the collection starts with.
     *
     * @return array<string, TStored>
     */
    abstract protected function seedRecords(): array;

    /**
     * Get the stored records, seeding them on first use.
     *
     * @return array<string, TStored>
     */
    protected function records(): array
    {
        if (! $this->session->has($this->sessionKey())) {
            $seed = $this->seedRecords();

            $this->session->put($this->sessionKey(), $seed);
            $this->session->put($this->sessionKey().'_sequence', $this->highestSeededNumber($seed));
        }

        return $this->session->get($this->sessionKey(), []);
    }

    /**
     * Get one stored record or fail.
     *
     * @return TStored
     */
    protected function storedOrFail(string $id): array
    {
        return $this->records()[$id] ?? throw new InvalidArgumentException("Record [{$id}] does not exist.");
    }

    /**
     * Save a record under its identifier.
     *
     * @param  TStored  $record
     */
    protected function save(string $id, array $record): void
    {
        $records = $this->records();
        $records[$id] = $record;

        $this->session->put($this->sessionKey(), $records);
    }

    /**
     * Remove a record.
     */
    protected function remove(string $id): void
    {
        $records = $this->records();

        unset($records[$id]);

        $this->session->put($this->sessionKey(), $records);
    }

    /**
     * Generate the next identifier in sequence.
     */
    protected function nextIdentifier(): string
    {
        $this->records();

        $sequence = (int) $this->session->get($this->sessionKey().'_sequence', 0) + 1;

        $this->session->put($this->sessionKey().'_sequence', $sequence);

        return sprintf('%s-%03d', $this->identifierPrefix(), $sequence);
    }

    /**
     * @param  array<string, TStored>  $seed
     */
    protected function highestSeededNumber(array $seed): int
    {
        $numbers = array_map(fn (string $id): int => (int) substr($id, strlen($this->identifierPrefix()) + 1), array_keys($seed));

        return $numbers === [] ? 0 : max($numbers);
    }
}
