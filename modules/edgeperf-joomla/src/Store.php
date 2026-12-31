<?php

declare(strict_types=1);

namespace EdgePerf\Joomla;

use Joomla\Database\DatabaseDriver;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\Exception\ExecutionFailureException;
use Joomla\Database\ParameterType;
use Joomla\Database\QueryInterface;

/** Named values in #__edgeperf_store: the learned profile, the write budget, timestamps. */
final class Store
{
    public const TABLE = '#__edgeperf_store';

    public function __construct(private readonly DatabaseInterface $db) {}

    public function get(string $name): ?string
    {
        $query = $this->query()
            ->select($this->quote('value'))
            ->from($this->quote(self::TABLE))
            ->where($this->quote('name') . ' = :name')
            ->bind(':name', $name);
        $value = $this->db->setQuery($query)->loadResult();

        return is_string($value) ? $value : null;
    }

    public function put(string $name, string $value): void
    {
        $now = time();
        if ($this->get($name) !== null) {
            $this->update($name, $value, $now);

            return;
        }
        try {
            $this->insert($name, $value, $now);
        } catch (ExecutionFailureException) {
            $this->update($name, $value, $now); // inserted concurrently: last write wins
        }
    }

    public function delete(string $name): void
    {
        $query = $this->query()
            ->delete($this->quote(self::TABLE))
            ->where($this->quote('name') . ' = :name')
            ->bind(':name', $name);
        $this->db->setQuery($query)->execute();
    }

    /** On its own: bind() takes references, and put() needs its values again after a failed insert. */
    private function insert(string $name, string $value, int $now): void
    {
        $query = $this->query()
            ->insert($this->quote(self::TABLE))
            ->columns($this->db->quoteName(['name', 'value', 'updated']))
            ->values(':name, :value, :updated')
            ->bind(':name', $name)
            ->bind(':value', $value)
            ->bind(':updated', $now, ParameterType::INTEGER);
        $this->db->setQuery($query)->execute();
    }

    private function update(string $name, string $value, int $now): void
    {
        $query = $this->query()
            ->update($this->quote(self::TABLE))
            ->set([$this->quote('value') . ' = :value', $this->quote('updated') . ' = :updated'])
            ->where($this->quote('name') . ' = :name')
            ->bind(':value', $value)
            ->bind(':updated', $now, ParameterType::INTEGER)
            ->bind(':name', $name);
        $this->db->setQuery($query)->execute();
    }

    /**
     * Joomla 5.4's DatabaseInterface has no createQuery(), only its drivers have it; Joomla 6 declares it. getQuery(true)
     * exists on both and logs a deprecation. For the release that drops Joomla 5: $this->db->createQuery().
     */
    private function query(): QueryInterface
    {
        return $this->db instanceof DatabaseDriver ? $this->db->createQuery() : $this->db->getQuery(true);
    }

    /** quoteName() declares "array|string" whatever it is given; one name gives one string. */
    private function quote(string $name): string
    {
        $quoted = $this->db->quoteName($name);

        return is_string($quoted) ? $quoted : throw new \UnexpectedValueException('quoteName() gave no string for ' . $name);
    }
}
