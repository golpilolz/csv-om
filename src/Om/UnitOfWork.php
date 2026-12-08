<?php

declare(strict_types=1);

namespace Golpilolz\CsvOm\Om;

use Golpilolz\CsvOm\Exception\ConcurrentModificationException;
use Golpilolz\CsvOm\Exception\ConversionException;
use Golpilolz\CsvOm\Exception\HydrationException;
use Golpilolz\CsvOm\Exception\PersistenceException;
use Golpilolz\CsvOm\Exception\QueryException;
use Golpilolz\CsvOm\Exception\StorageException;
use Golpilolz\CsvOm\Om\Event\EventManager;
use Golpilolz\CsvOm\Om\Event\Events;
use Golpilolz\CsvOm\Om\Event\FlushEventArgs;
use Golpilolz\CsvOm\Om\Event\LifecycleEventArgs;
use Golpilolz\CsvOm\Om\Event\PreUpdateEventArgs;
use Golpilolz\CsvOm\Om\Hydrator\ObjectHydrator;
use Golpilolz\CsvOm\Om\Collection\Collection;
use Golpilolz\CsvOm\Om\Mapping\GeneratedValue;
use Golpilolz\CsvOm\Om\Mapping\JoinColumn;
use Golpilolz\CsvOm\Om\Mapping\Types;
use Golpilolz\CsvOm\Om\Metadata\AssociationMapping;
use Golpilolz\CsvOm\Om\Metadata\ClassMetadata;
use Golpilolz\CsvOm\Om\Metadata\FieldMapping;
use Golpilolz\CsvOm\Om\Metadata\MetadataFactory;
use Golpilolz\CsvOm\Om\Query\Comparison;
use Golpilolz\CsvOm\Om\Query\Composite;
use Golpilolz\CsvOm\Om\Query\Expression;
use Golpilolz\CsvOm\Om\Query\Operator;
use Golpilolz\CsvOm\Om\Type\TypeConverter;
use Golpilolz\CsvOm\Storage\CsvStorageInterface;
use Golpilolz\CsvOm\Storage\CsvStream;
use Golpilolz\CsvOm\Storage\Fingerprint;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;

/**
 * Loads entity files on demand, keeps the identity map and writes changes back on flush().
 *
 * A file is read once, when its entity is first used, and every row is converted at that moment, so
 * invalid data is reported immediately. The loaded table doubles as the change-tracking snapshot: on
 * flush, each managed object is compared to its row, and only changed rows get their mapped cells
 * replaced. Unmapped columns and unchanged rows are written back exactly as they were read.
 */
final class UnitOfWork
{
    private const int STATE_MANAGED = 1;
    private const int STATE_NEW = 2;
    private const int STATE_REMOVED = 3;

    /** @var array<class-string, Table> */
    private array $tables = [];

    /** @var array<class-string, ClassMetadata<object>> metadata of every class with a table or managed objects */
    private array $metadata = [];

    /** @var array<class-string, array<string, object>> class => canonical id => object */
    private array $identityMap = [];

    /** @var array<int, array{class: class-string, id: string, state: int}> spl_object_id => entity state */
    private array $states = [];

    /** @var array<string, array{files: array<string, array{header: list<string>, extra: list<string>, fingerprint: string}>, rows: list<array{raw: array<string, string>, owner: string, target: string, file: string}>, listing: string}> "Owner::field" => loaded many-to-many join file(s) */
    private array $joinTables = [];

    private readonly MetadataFactory $metadataFactory;

    /** @var array<string, \ReflectionMethod> "Class::method" => entity callback */
    private array $callbackReflections = [];

    /** Default of {@see self::$maxCachedCells}: about 50 MB (~200 bytes per cell). */
    public const int DEFAULT_MAX_CACHED_CELLS = 250_000;

    /** Version of the cached scans: bump it when what a scan stores, or how cells are validated or ids canonicalized, changes. */
    private const int SCAN_CACHE_VERSION = 1;

    /**
     * @param int $maxCachedCells memory budget of one loaded table, in cells (rows x mapped columns): within it the
     *        mapped cells are kept, so a file is read once; above it only row offsets are kept and rows are read
     *        back from the file on demand. 0 never keeps cells.
     * @param CacheItemPoolInterface|null $cache keeps the scan of each file (ids, row offsets, mapped cells) across
     *        requests, keyed by the file's content hash and the entity's mapping, so an unchanged file is not parsed
     *        again; only files within the cell budget are cached
     */
    public function __construct(
        private readonly CsvStorageInterface $storage,
        private readonly ObjectHydrator $hydrator,
        private readonly TypeConverter $converter,
        ?MetadataFactory $metadataFactory = null,
        private readonly ?EventManager $eventManager = null,
        private readonly ?ObjectManagerInterface $objectManager = null,
        private readonly int $maxCachedCells = self::DEFAULT_MAX_CACHED_CELLS,
        private readonly ?CacheItemPoolInterface $cache = null,
    ) {
        $this->metadataFactory = $metadataFactory ?? new MetadataFactory();
    }

    /**
     * @template T of object
     * @param ClassMetadata<T> $metadata
     * @return T|null
     */
    public function find(ClassMetadata $metadata, mixed $id): ?object
    {
        $canonicalId = $this->canonicalId($metadata, $id);
        if ($canonicalId === null) {
            return null;
        }

        if (isset($this->identityMap[$metadata->className][$canonicalId])) {
            return $this->identityMap[$metadata->className][$canonicalId];
        }

        $table = $this->getTable($metadata);
        if (!isset($table->rows[$canonicalId])) {
            return null;
        }

        return $this->materialize($metadata, $canonicalId, $table->rows->cells($canonicalId));
    }

    /**
     * @template T of object
     * @param ClassMetadata<T> $metadata
     * @param array<string, mixed>|Expression $criteria
     * @param array<string, string> $orderBy
     * @return list<T>
     */
    public function findBy(ClassMetadata $metadata, array|Expression $criteria, array $orderBy = [], ?int $limit = null, int $offset = 0): array
    {
        if ($limit !== null && $limit < 0) {
            throw QueryException::invalidLimit('limit', $limit);
        }
        if ($offset < 0) {
            throw QueryException::invalidLimit('offset', $offset);
        }

        $ids = $this->match($metadata, $criteria);
        if ($orderBy !== []) {
            $ids = $this->sort($metadata, $ids, $orderBy);
        }
        $ids = array_slice($ids, $offset, $limit);

        $table = $this->getTable($metadata);
        $objects = [];
        foreach ($ids as $id) {
            $id = (string) $id;
            $objects[] = $this->identityMap[$metadata->className][$id] ?? $this->materialize($metadata, $id, $table->rows->cells($id));
        }

        return $objects;
    }

    /**
     * @param ClassMetadata<object> $metadata
     * @param array<string, mixed>|Expression $criteria
     */
    public function count(ClassMetadata $metadata, array|Expression $criteria = []): int
    {
        return count($this->match($metadata, $criteria));
    }

    /**
     * Schedules a new object for insertion. Persisting an already managed object is a no-op;
     * persisting an object scheduled for removal cancels the removal.
     *
     * @param ClassMetadata<object> $metadata
     */
    public function persist(ClassMetadata $metadata, object $object): void
    {
        $oid = spl_object_id($object);
        if (isset($this->states[$oid])) {
            if ($this->states[$oid]['state'] === self::STATE_REMOVED) {
                $this->states[$oid]['state'] = self::STATE_MANAGED;
            }

            return;
        }

        // Before the id is read, so the event can set it (or a date, a slug, ...).
        $this->fire(Events::PRE_PERSIST, $metadata, $object);

        if ($metadata->isDirectory()) {
            $this->targetFile($metadata, $object); // validates the file now, and fills #[SourceFile]
        }

        $id = $this->hydrator->extractId($metadata, $object);
        if ($id === null && $metadata->idGenerator !== null) {
            $id = $this->generateId($metadata);
            $this->hydrator->setProperty(
                $metadata->className,
                $object,
                $metadata->idField,
                $this->converter->toPhp($id, $metadata->getIdMapping()),
            );
        }
        if ($id === null) {
            throw PersistenceException::missingId($metadata->className);
        }
        if (isset($this->identityMap[$metadata->className][$id]) || isset($this->getTable($metadata)->rows[$id])) {
            throw PersistenceException::duplicateId($metadata->className, $id);
        }

        $this->identityMap[$metadata->className][$id] = $object;
        $this->states[$oid] = ['class' => $metadata->className, 'id' => $id, 'state' => self::STATE_NEW];

        // A new object owns its to-many collections: start them empty so they are never lazily loaded.
        foreach ($metadata->associationMappings as $field => $association) {
            if ($association->isToMany() && !$this->hydrator->isInitialized($metadata->className, $object, $field)) {
                $this->hydrator->setProperty($metadata->className, $object, $field, new Collection());
            }
        }
    }

    /**
     * Canonical id for a new object of a class with a generated id. Ids of new and removed-but-unflushed
     * objects are in the identity map, so they count as used.
     *
     * @param ClassMetadata<object> $metadata
     */
    private function generateId(ClassMetadata $metadata): string
    {
        if ($metadata->idGenerator === GeneratedValue::UUID) {
            $bytes = random_bytes(16);
            $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x40);
            $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);

            return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
        }

        $max = 0;
        foreach ($this->getTable($metadata)->rows->ids() as $id) {
            $max = max($max, (int) $id);
        }
        foreach (array_keys($this->identityMap[$metadata->className] ?? []) as $id) {
            $max = max($max, (int) $id);
        }

        return (string) ($max + 1);
    }

    /**
     * Schedules a managed object for removal. Removing a new, never flushed object just cancels its insertion.
     *
     * @param ClassMetadata<object> $metadata
     */
    public function remove(ClassMetadata $metadata, object $object): void
    {
        $oid = spl_object_id($object);
        $state = $this->states[$oid] ?? null;
        if ($state === null || $state['class'] !== $metadata->className) {
            throw PersistenceException::notManaged($metadata->className, 'remove');
        }

        if ($state['state'] === self::STATE_NEW) {
            $this->detach($oid);

            return;
        }

        if ($state['state'] === self::STATE_MANAGED) {
            $this->fire(Events::PRE_REMOVE, $metadata, $object);
        }
        $this->states[$oid]['state'] = self::STATE_REMOVED;
    }

    /**
     * True for objects that are managed and not scheduled for removal.
     */
    public function contains(object $object): bool
    {
        $state = $this->states[spl_object_id($object)] ?? null;

        return $state !== null && $state['state'] !== self::STATE_REMOVED;
    }

    /**
     * Writes every pending insertion, update and removal.
     *
     * All changes are computed and validated before any file is written, so a conversion error writes
     * nothing. Files are then written one by one: if writing one fails, the files written before it keep
     * their changes and the remaining changes stay pending.
     */
    public function flush(): void
    {
        $this->dispatchFlush(Events::PRE_FLUSH);
        $this->cascadePersist();
        $this->processRemovals();

        $plans = [];
        $postEvents = [Events::POST_PERSIST => [], Events::POST_UPDATE => [], Events::POST_REMOVE => []];
        foreach ($this->identityMap as $className => $objects) {
            $plan = $this->computeChanges($this->metadata[$className], $objects);
            if ($plan !== null) {
                $plans[$className] = $plan;
                foreach ($plan['events'] as [$event, $object]) {
                    $postEvents[$event][] = [$this->metadata[$className], $object];
                }
            }
        }
        $joinPlans = $this->computeJoinChanges();

        // Nothing is written if any file changed behind our back (the storage checks again under the lock).
        $writes = [];
        foreach ($plans as $className => $plan) {
            $metadata = $this->metadata[$className];
            $table = $this->getTable($metadata);
            $writes[$className] = $this->groupByFile($table, $plan);
            foreach (array_keys($writes[$className]) as $path) {
                $this->assertUnchanged($path, $table->file($path)?->fingerprint ?? Fingerprint::MISSING);
            }
            if ($metadata->isDirectory() && $this->listingKey($this->storage->listFiles($metadata->file, $metadata->recursive)) !== $table->listing) {
                throw ConcurrentModificationException::forFile($metadata->file);
            }
        }
        foreach ($joinPlans as $key => $plan) {
            foreach ($plan['files'] as $path => $file) {
                $this->assertUnchanged($path, $file['fingerprint']);
            }
            if ($plan['directory'] !== null) {
                $association = $this->joinAssociation($key);
                if ($this->listingKey($this->storage->listFiles($plan['directory'], $association->joinRecursive)) !== $this->joinTables[$key]['listing']) {
                    throw ConcurrentModificationException::forFile($plan['directory']);
                }
            }
        }

        foreach ($plans as $className => $plan) {
            $metadata = $this->metadata[$className];
            $table = $this->getTable($metadata);

            foreach ($writes[$className] as $path => $changes) {
                $tableFile = $table->file($path);
                $header = $tableFile->header ?? $metadata->getColumnNames();
                $fileIndex = $tableFile === null ? null : array_search($tableFile, $table->files, true);

                $this->storage->write(
                    $path,
                    $header,
                    (static function () use ($changes, $table, $header, $fileIndex): \Generator {
                        $blank = array_fill_keys($header, '');
                        // Rows are streamed from the old file; only the changed ones are held in memory.
                        // Cells in header order; the storage writes them by column name.
                        if ($fileIndex !== null) {
                            foreach ($table->rows->rowsOfFile($fileIndex) as $id => $row) {
                                if (!isset($changes['removedIds'][$id])) {
                                    yield array_replace($blank, $changes['changes'][$id] ?? $row);
                                }
                            }
                        }
                        foreach ($changes['changes'] as $id => $row) {
                            if (!isset($table->rows[$id])) {
                                yield array_replace($blank, $row);
                            }
                        }
                    })(),
                    $metadata->delimiter,
                    $metadata->enclosure,
                    $tableFile->fingerprint ?? Fingerprint::MISSING,
                );

                // The file changed: forget the loaded index and columns, the next read loads them again.
                unset($this->tables[$className]);
                foreach ($changes['inserted'] as $oid) {
                    $this->states[$oid]['state'] = self::STATE_MANAGED;
                }
                foreach ($changes['removed'] as $oid) {
                    $this->detach($oid);
                }
            }
        }

        foreach ($joinPlans as $key => $plan) {
            try {
                foreach ($plan['files'] as $path => $file) {
                    $header = $file['header'];
                    $this->storage->write(
                        $path,
                        $header,
                        (static function () use ($file, $header): \Generator {
                            foreach ($file['rows'] as $row) {
                                yield array_replace(array_fill_keys($header, ''), $row['raw']);
                            }
                        })(),
                        $plan['delimiter'],
                        $plan['enclosure'],
                        $file['fingerprint'],
                    );
                }
            } finally {
                // Files changed: the next read loads the join files again.
                unset($this->joinTables[$key]);
            }
        }

        // Post events fire once every file is written (none fires if a write failed).
        foreach ($postEvents as $event => $entries) {
            foreach ($entries as [$metadata, $object]) {
                $this->fire($event, $metadata, $object);
            }
        }
        $this->dispatchFlush(Events::POST_FLUSH);
    }

    /**
     * Splits the plan of an entity by the file each change belongs to.
     *
     * @param array{changes: array<string, array<string, string>>, targets: array<string, string>, removedIds: array<string, true>, inserted: array<int, string>, removed: list<int>, events: list<array{0: string, 1: object}>} $plan
     * @return array<string, array{changes: array<string, array<string, string>>, removedIds: array<string, true>, inserted: list<int>, removed: list<int>}> path => changes
     */
    private function groupByFile(Table $table, array $plan): array
    {
        $files = [];
        foreach ($plan['changes'] as $id => $row) {
            $files[$plan['targets'][$id]]['changes'][$id] = $row;
        }
        foreach ($plan['inserted'] as $oid => $path) {
            $files[$path]['inserted'][] = $oid;
        }
        foreach ($plan['removed'] as $oid) {
            $id = $this->states[$oid]['id'];
            $path = $table->fileOfRow($id)->path;
            $files[$path]['removedIds'][$id] = true;
            $files[$path]['removed'][] = $oid;
        }

        $grouped = [];
        foreach ($files as $path => $file) {
            $grouped[$path] = $file + ['changes' => [], 'removedIds' => [], 'inserted' => [], 'removed' => []];
        }

        return $grouped;
    }

    /**
     * @param list<string> $paths
     */
    private function listingKey(array $paths): string
    {
        return md5(implode("\n", $paths));
    }

    /**
     * Path (relative to the configured directory) of the file a new object is added to, checked: the
     * #[SourceFile] value or else the entity's newFile. Writes the value back to the property.
     *
     * @param ClassMetadata<object> $metadata
     */
    private function targetFile(ClassMetadata $metadata, object $object): string
    {
        if (!$metadata->isDirectory()) {
            return $metadata->file;
        }

        $field = (string) $metadata->sourceFileField;
        $value = $metadata->sourceFileField === null ? null : $this->hydrator->getProperty($metadata->className, $object, $field);
        $relative = is_string($value) && $value !== '' ? $value : ($metadata->newFile ?? throw PersistenceException::noTargetFile($metadata->className));
        if (($reason = $metadata->invalidSourcePath($relative)) !== null) {
            throw PersistenceException::invalidTargetFile($metadata->className, $relative, $reason);
        }
        if ($metadata->sourceFileField !== null && $value !== $relative) {
            $this->hydrator->setProperty($metadata->className, $object, $field, $relative);
        }

        return $metadata->file . '/' . $relative;
    }

    /**
     * Path of a file of a directory entity relative to the entity directory.
     *
     * @param ClassMetadata<object> $metadata
     */
    private function relativePath(ClassMetadata $metadata, string $path): string
    {
        return substr($path, strlen($metadata->file) + 1);
    }

    private function assertUnchanged(string $file, string $loadedFingerprint): void
    {
        if ($this->storage->fingerprint($file) !== $loadedFingerprint) {
            throw ConcurrentModificationException::forFile($file);
        }
    }

    private function dispatchFlush(string $event): void
    {
        if ($this->eventManager?->hasListeners($event)) {
            $this->eventManager->dispatch($event, new FlushEventArgs($this->objectManager ?? throw $this->noObjectManager()));
        }
    }

    /**
     * Runs the entity callbacks, then the listeners, of an event. Returns whether anything ran.
     *
     * @param ClassMetadata<object> $metadata
     * @param array<string, array{0: mixed, 1: mixed}>|null $changeSet only for preUpdate
     */
    private function fire(string $event, ClassMetadata $metadata, object $object, ?array $changeSet = null): bool
    {
        $callbacks = $metadata->lifecycleCallbacks[$event] ?? [];
        $listening = $this->eventManager?->hasListeners($event) ?? false;
        if ($callbacks === [] && !$listening) {
            return false;
        }

        $objectManager = $this->objectManager ?? throw $this->noObjectManager();
        $args = $changeSet === null
            ? new LifecycleEventArgs($object, $objectManager)
            : new PreUpdateEventArgs($object, $objectManager, $changeSet);

        foreach ($callbacks as $method) {
            $reflection = $this->callbackReflections[$metadata->className . '::' . $method] ??= new \ReflectionMethod($metadata->className, $method);
            $reflection->getNumberOfParameters() === 0 ? $reflection->invoke($object) : $reflection->invoke($object, $args);
        }
        if ($listening) {
            $this->eventManager->dispatch($event, $args);
        }

        return true;
    }

    private function noObjectManager(): \LogicException
    {
        return new \LogicException('Lifecycle events need the UnitOfWork to be created by an ObjectManager.');
    }

    /**
     * Detaches every object and forgets loaded tables: the next read sees the files again.
     */
    public function clear(): void
    {
        $this->tables = [];
        $this->metadata = [];
        $this->identityMap = [];
        $this->states = [];
        $this->joinTables = [];
    }

    /**
     * Raw row (mapped and unmapped columns) as loaded from the file, or null if the id is not in the file.
     *
     * @param ClassMetadata<object> $metadata
     * @return array<string, string>|null
     */
    public function getOriginalRow(ClassMetadata $metadata, mixed $id): ?array
    {
        $canonicalId = $this->canonicalId($metadata, $id);

        return $canonicalId === null ? null : ($this->getTable($metadata)->rows[$canonicalId] ?? null);
    }

    /**
     * @param ClassMetadata<object> $metadata
     */
    public function getTable(ClassMetadata $metadata): Table
    {
        $this->metadata[$metadata->className] ??= $metadata;

        return $this->tables[$metadata->className] ??= $this->load($metadata);
    }

    /**
     * @param ClassMetadata<object> $metadata
     * @param array<string, object> $objects canonical id => object
     * @return array{changes: array<string, array<string, string>>, targets: array<string, string>, removedIds: array<string, true>, inserted: array<int, string>, removed: list<int>, events: list<array{0: string, 1: object}>}|null
     */
    private function computeChanges(ClassMetadata $metadata, array $objects): ?array
    {
        $table = $this->getTable($metadata);
        $changes = [];
        $targets = [];
        $removedIds = [];
        $inserted = [];
        $removed = [];
        $events = [];
        $changed = false;

        foreach ($objects as $id => $object) {
            $id = (string) $id;
            $oid = spl_object_id($object);
            $state = $this->states[$oid]['state'];

            if ($state === self::STATE_REMOVED) {
                $removedIds[$id] = true;
                $removed[] = $oid;
                $events[] = [Events::POST_REMOVE, $object];
                $changed = true;
                continue;
            }

            $cells = $this->hydrator->extract($metadata, $object) + $this->associationCells($metadata, $object, $id);
            $newId = $cells[$metadata->getIdColumn()];
            if ($newId !== $id) {
                throw PersistenceException::identifierChanged($metadata->className, $id, $newId);
            }

            if ($state === self::STATE_NEW) {
                $path = $this->targetFile($metadata, $object);
                $raw = array_fill_keys($table->file($path)?->extraColumns ?? [], '');
                $inserted[$oid] = $path;
                $events[] = [Events::POST_PERSIST, $object];
            } else {
                $path = $table->fileOfRow($id)->path;
                $this->assertSourceFileUnchanged($metadata, $object, $id, $path);
                $original = $table->rows->cells($id);
                if ($this->sameValues($metadata, $cells, $original)) {
                    continue;
                }
                // The event may still change the object: the row is computed again afterwards.
                if ($this->fire(Events::PRE_UPDATE, $metadata, $object, $this->changeSet($metadata, $object, $cells, $original))) {
                    $cells = $this->hydrator->extract($metadata, $object) + $this->associationCells($metadata, $object, $id);
                    if ($cells[$metadata->getIdColumn()] !== $id) {
                        throw PersistenceException::identifierChanged($metadata->className, $id, $cells[$metadata->getIdColumn()]);
                    }
                    if ($this->sameValues($metadata, $cells, $original)) {
                        continue;
                    }
                }
                $events[] = [Events::POST_UPDATE, $object];
                // Keep unmapped cells as read (whole row, from the file); replace mapped ones.
                $raw = $table->rows[$id];
            }

            foreach ($cells as $column => $value) {
                $raw[$column] = $value ?? '';
            }
            $changes[$id] = $raw;
            $targets[$id] = $path;
            $changed = true;
        }

        return $changed ? ['changes' => $changes, 'targets' => $targets, 'removedIds' => $removedIds, 'inserted' => $inserted, 'removed' => $removed, 'events' => $events] : null;
    }

    /**
     * @param ClassMetadata<object> $metadata
     */
    private function assertSourceFileUnchanged(ClassMetadata $metadata, object $object, string $id, string $path): void
    {
        if ($metadata->sourceFileField === null) {
            return;
        }
        $value = $this->hydrator->getProperty($metadata->className, $object, $metadata->sourceFileField);
        $relative = $this->relativePath($metadata, $path);
        if (is_string($value) && $value !== '' && $value !== $relative) {
            throw PersistenceException::sourceFileChanged($metadata->className, $id, $relative, $value);
        }
    }

    /**
     * Scalar fields whose current value differs from the loaded row: field => [value in the file, current value].
     *
     * @param ClassMetadata<object> $metadata
     * @param array<string, ?string> $cells column => canonical value, from the object
     * @param array<string, string> $original the row as loaded
     * @return array<string, array{0: mixed, 1: mixed}>
     */
    private function changeSet(ClassMetadata $metadata, object $object, array $cells, array $original): array
    {
        $changes = [];
        foreach ($metadata->fieldMappings as $field => $mapping) {
            if ($cells[$mapping->columnName] !== $this->canonicalCell($metadata, $mapping, $original[$mapping->columnName])) {
                $changes[$field] = [
                    $this->converter->toPhp($original[$mapping->columnName], $mapping),
                    $this->hydrator->getProperty($metadata->className, $object, $field),
                ];
            }
        }

        return $changes;
    }

    /**
     * Whether the object's cells equal the loaded row, compared as canonical strings (so `007` and `7` are equal).
     *
     * @param array<string, ?string> $cells column => canonical value, from the object
     * @param array<string, string> $raw the row as loaded
     */
    private function sameValues(ClassMetadata $metadata, array $cells, array $raw): bool
    {
        foreach ($metadata->columnMappings as $mapping) {
            if ($cells[$mapping->columnName] !== $this->canonicalCell($metadata, $mapping, $raw[$mapping->columnName])) {
                return false;
            }
        }

        return true;
    }

    private function detach(int $oid): void
    {
        $state = $this->states[$oid];
        unset($this->identityMap[$state['class']][$state['id']], $this->states[$oid]);
    }

    private function load(ClassMetadata $metadata): Table
    {
        if ($metadata->isDirectory()) {
            $paths = $this->storage->listFiles($metadata->file, $metadata->recursive);
        } elseif ($this->storage->exists($metadata->file)) {
            $paths = [$metadata->file];
        } else {
            return new Table([new TableFile($metadata->file, $metadata->getColumnNames(), [], Fingerprint::MISSING)], new RowIndex());
        }

        $columns = $metadata->getColumnNames();
        // Mapped cells are kept while the table fits in the memory budget, so the file is read only once.
        $maxRows = intdiv($this->maxCachedCells, max(1, count($columns)));
        $cells = $maxRows > 0 ? [] : null;

        $files = [];
        $streams = [];
        $fileIds = [];
        $offsets = [];
        foreach ($paths as $path) {
            $stream = $this->storage->open($path, $metadata->delimiter, $metadata->enclosure);

            $missing = array_diff($metadata->getColumnNames(), $stream->header);
            if ($missing !== []) {
                throw new StorageException(sprintf(
                    'CSV file "%s" of entity "%s" is missing mapped columns: %s.',
                    $path,
                    $metadata->className,
                    implode(', ', $missing),
                ));
            }

            // A file within the budget is scanned once and its scan cached: later requests skip parsing it.
            $cacheItem = $maxRows > 0 ? $this->scanCacheItem($metadata, $path, $stream) : null;
            $cached = $cacheItem?->isHit() ? $cacheItem->get() : null;
            $scan = $cacheItem !== null && $cached === null ? ['ids' => [], 'offsets' => [], 'cells' => []] : null;

            $ids = [];
            $index = 0;
            foreach ($cached !== null ? self::cachedRows($cached) : $this->scannedRows($metadata, $stream, $columns) as $offset => [$id, $raw]) {
                if (isset($offsets[$id])) {
                    throw new StorageException(sprintf(
                        'CSV file "%s" of entity "%s" has duplicate id "%s" (data row %d)%s.',
                        $path,
                        $metadata->className,
                        $id,
                        $index + 1,
                        $metadata->isDirectory() ? sprintf(', already in "%s"', $paths[$this->fileOfLoadedId($fileIds, $ids, $id, count($files))]) : '',
                    ));
                }
                $offsets[$id] = $offset;
                $ids[] = $id;
                ++$index;
                if ($cells !== null) {
                    $cells[$id] = $raw;
                    if (count($cells) > $maxRows) {
                        $cells = null;
                    }
                }
                if ($scan !== null) {
                    $scan['ids'][] = $id;
                    $scan['offsets'][] = $offset;
                    $scan['cells'][] = $raw;
                    if (count($scan['ids']) > $maxRows) {
                        $scan = null; // this file alone is over the budget: not cached
                    }
                }
            }
            if ($cacheItem !== null && $scan !== null) {
                $this->cache?->save($cacheItem->set($scan));
            }

            $files[] = new TableFile($path, $stream->header, array_values(array_diff($stream->header, $metadata->getColumnNames())), $stream->fingerprint);
            $streams[] = $stream;
            $fileIds[] = $ids;
        }

        return new Table(
            $files,
            new RowIndex($offsets, $streams, $fileIds, $cells),
            $metadata->isDirectory() ? $this->listingKey($paths) : '',
        );
    }

    /**
     * Rows of a file as it is read: every row is converted once, now, so invalid data is reported on first use.
     *
     * @param list<string> $columns mapped columns, the only ones kept
     * @return \Generator<int, array{string, array<string, string>}> byte offset => [canonical id, mapped cells]
     */
    private function scannedRows(ClassMetadata $metadata, CsvStream $stream, array $columns): \Generator
    {
        foreach ($stream->records($columns) as $offset => $raw) {
            yield $offset => [$this->validateRow($metadata, $raw), $raw];
        }
    }

    /**
     * Rows of a cached scan (already validated when it was made), like {@see self::scannedRows()}.
     *
     * @param array{ids: list<string>, offsets: list<int>, cells: list<array<string, string>>} $scan
     * @return \Generator<int, array{string, array<string, string>}>
     */
    private static function cachedRows(array $scan): \Generator
    {
        foreach ($scan['ids'] as $i => $id) {
            yield $scan['offsets'][$i] => [$id, $scan['cells'][$i]];
        }
    }

    /**
     * Cache item of the scan of a file: keyed by its content (not its fingerprint: an edit made outside the bundle
     * within the same second, keeping the size, must not be served stale) and by everything that decides how its
     * rows are read and converted. Null without a cache, or when the file changed while it was being hashed.
     */
    private function scanCacheItem(ClassMetadata $metadata, string $path, CsvStream $stream): ?CacheItemInterface
    {
        if ($this->cache === null) {
            return null;
        }
        $contentHash = $stream->contentHash();
        if ($contentHash === null) {
            return null;
        }

        $mapping = [];
        foreach ($metadata->columnMappings as $field => $column) {
            $mapping[] = [$field, $column->columnName, $column->type, $column->nullable, $column->enumType, $column->format];
        }

        return $this->cache->getItem('csv_om.scan.' . hash('xxh128', serialize([
            self::SCAN_CACHE_VERSION,
            $metadata->className,
            $metadata->getIdColumn(),
            $mapping,
            $stream->header,
            $path,
            $contentHash,
        ])));
    }

    /**
     * Index of the file that already holds an id, while loading (error reporting only).
     *
     * @param list<list<string>> $fileIds ids of the files loaded so far
     * @param list<string> $currentIds ids of the file being loaded
     */
    private function fileOfLoadedId(array $fileIds, array $currentIds, string $id, int $current): int
    {
        foreach ($fileIds as $index => $ids) {
            if (in_array($id, $ids, true)) {
                return $index;
            }
        }

        return $current;
    }

    /**
     * Checks that every mapped cell of a raw row can be converted, and returns the canonical id of the row.
     *
     * @param array<string, string> $raw
     */
    private function validateRow(ClassMetadata $metadata, array $raw): string
    {
        try {
            foreach ($metadata->columnMappings as $mapping) {
                $this->converter->toPhp($raw[$mapping->columnName], $mapping);
            }

            return (string) $this->converter->toCsv($this->converter->toPhp($raw[$metadata->getIdColumn()], $metadata->getIdMapping()), $metadata->getIdMapping());
        } catch (ConversionException $e) {
            throw ConversionException::forEntity($metadata->className, $raw[$metadata->getIdColumn()], $e);
        }
    }

    /**
     * Canonical CSV string of a raw cell: what the value would be written as (`007` => `7`, empty => null when nullable).
     */
    private function canonicalCell(ClassMetadata $metadata, FieldMapping $mapping, string $cell): ?string
    {
        // Plain strings are their own canonical form (except an empty nullable cell): no conversion needed.
        if ($mapping->type === Types::STRING && $mapping->enumType === null) {
            return $cell === '' && $mapping->nullable ? null : $cell;
        }

        return $this->converter->toCsv($this->converter->toPhp($cell, $mapping), $mapping);
    }

    /**
     * Canonical value of one field for every row, computed on first use and kept: only the fields that are
     * actually filtered on are held in memory.
     *
     * @return array<string, ?string> row id => canonical value
     */
    private function canonicalColumn(ClassMetadata $metadata, Table $table, string $field): array
    {
        if (isset($table->canonicalColumns[$field])) {
            return $table->canonicalColumns[$field];
        }

        $mapping = $metadata->columnMappings[$field];
        $column = [];
        foreach ($table->rows->allCells() as $id => $raw) {
            $column[$id] = $this->canonicalCell($metadata, $mapping, $raw[$mapping->columnName]);
        }

        return $table->canonicalColumns[$field] = $column;
    }

    /**
     * PHP value of one field for every row, for sorting; computed on first use and kept.
     *
     * @return array<string, mixed> row id => value
     */
    private function valueColumn(ClassMetadata $metadata, Table $table, string $field): array
    {
        if (isset($table->valueColumns[$field])) {
            return $table->valueColumns[$field];
        }

        $mapping = $metadata->columnMappings[$field];
        $column = [];
        foreach ($table->rows->allCells() as $id => $raw) {
            $column[$id] = $this->converter->toPhp($raw[$mapping->columnName], $mapping);
        }

        return $table->valueColumns[$field] = $column;
    }

    /**
     * @param array<string, string> $raw
     */
    private function materialize(ClassMetadata $metadata, string $canonicalId, array $raw): object
    {
        $object = $this->hydrator->hydrate($metadata, $raw);
        if ($metadata->sourceFileField !== null) {
            $path = $this->getTable($metadata)->fileOfRow($canonicalId)->path;
            $this->hydrator->setProperty($metadata->className, $object, $metadata->sourceFileField, $this->relativePath($metadata, $path));
        }
        $this->identityMap[$metadata->className][$canonicalId] = $object;
        $oid = spl_object_id($object);
        $this->states[$oid] = ['class' => $metadata->className, 'id' => $canonicalId, 'state' => self::STATE_MANAGED];

        // The object is in the identity map before its relations are resolved, so cycles end on it.
        try {
            $this->resolveAssociations($metadata, $object, $raw, $canonicalId);
        } catch (\Throwable $e) {
            $this->detach($oid);

            throw $e;
        }

        $this->fire(Events::POST_LOAD, $metadata, $object);

        return $object;
    }

    /**
     * Sets the relation properties of a freshly hydrated object: owning to-one and inverse to-one are
     * resolved now (through the identity map); to-many get a collection loaded on first access.
     *
     * @param ClassMetadata<object> $metadata
     * @param array<string, string> $raw
     */
    private function resolveAssociations(ClassMetadata $metadata, object $object, array $raw, string $id): void
    {
        foreach ($metadata->associationMappings as $field => $association) {
            $target = $this->metadataFactory->getMetadataFor($association->targetEntity);

            if ($association->joinMapping !== null) {
                $targetId = $this->converter->toPhp($raw[$association->joinMapping->columnName], $association->joinMapping);
                $value = null;
                if ($targetId !== null) {
                    $value = $this->find($target, $targetId)
                        ?? throw HydrationException::danglingReference($metadata->className, $id, $field, $target->className, (string) ($targetId instanceof \BackedEnum ? $targetId->value : $targetId));
                }
                $this->hydrator->setProperty($metadata->className, $object, $field, $value);
            } elseif ($association->isToOne()) {
                $value = $this->findBy($target, [(string) $association->mappedBy => $object], [], 1)[0] ?? null;
                if ($value !== null || $association->nullable) {
                    $this->hydrator->setProperty($metadata->className, $object, $field, $value);
                }
            } else {
                $this->hydrator->setProperty(
                    $metadata->className,
                    $object,
                    $field,
                    Collection::lazy(fn (): array => $this->loadCollection($metadata, $association, $object, $id)),
                );
            }
        }
    }

    /**
     * @param ClassMetadata<object> $metadata
     * @return list<object>
     */
    private function loadCollection(ClassMetadata $metadata, AssociationMapping $association, object $owner, string $id): array
    {
        $target = $this->metadataFactory->getMetadataFor($association->targetEntity);
        if ($association->type === AssociationMapping::ONE_TO_MANY) {
            return $this->findBy($target, [(string) $association->mappedBy => $owner]);
        }

        // Many-to-many: the join file belongs to the owning side.
        if ($association->isOwning()) {
            $owning = $metadata;
            $owningAssociation = $association;
        } else {
            $owning = $target;
            $owningAssociation = $target->getAssociationMapping((string) $association->mappedBy);
        }

        $objects = [];
        foreach ($this->joinTable($owning, $owningAssociation)['rows'] as $row) {
            [$match, $otherId] = $association->isOwning() ? [$row['owner'], $row['target']] : [$row['target'], $row['owner']];
            if ($match !== $id) {
                continue;
            }
            $objects[] = $this->find($target, $otherId)
                ?? throw HydrationException::danglingReference($owning->className, $row['owner'], $owningAssociation->fieldName, $owningAssociation->targetEntity, $row['target']);
        }

        return $objects;
    }

    /**
     * Loaded many-to-many join file (or directory of join files) of an owning association.
     *
     * @param ClassMetadata<object> $owner
     * @return array{files: array<string, array{header: list<string>, extra: list<string>, fingerprint: string}>, rows: list<array{raw: array<string, string>, owner: string, target: string, file: string}>, listing: string}
     */
    private function joinTable(ClassMetadata $owner, AssociationMapping $association): array
    {
        $key = $owner->className . '::' . $association->fieldName;
        if (isset($this->joinTables[$key])) {
            return $this->joinTables[$key];
        }

        $ownerColumn = (string) $association->joinOwnerColumn;
        $targetColumn = (string) $association->joinTargetColumn;
        $default = [$ownerColumn, $targetColumn];
        $listing = '';
        if ($association->joinDirectory) {
            $paths = $this->storage->listFiles((string) $association->joinFile, $association->joinRecursive);
            $listing = $this->listingKey($paths);
        } else {
            $paths = [(string) $association->joinFile];
        }

        $target = $this->metadataFactory->getMetadataFor($association->targetEntity);
        $files = [];
        $rows = [];
        foreach ($paths as $file) {
            // Taken before reading: if the file changes in between, the flush fails instead of overwriting it.
            $fingerprint = $this->storage->fingerprint($file);
            if (!$this->storage->exists($file)) {
                $files[$file] = ['header' => $default, 'extra' => [], 'fingerprint' => $fingerprint];
                continue;
            }

            $csv = $this->storage->read($file, $owner->delimiter, $owner->enclosure);
            $missing = array_diff($default, $csv->header);
            if ($missing !== []) {
                throw new StorageException(sprintf('Join file "%s" of "%s::$%s" is missing columns: %s.', $file, $owner->className, $association->fieldName, implode(', ', $missing)));
            }

            foreach ($csv->rows as $index => $raw) {
                try {
                    $ownerId = $this->converter->canonicalize($raw[$ownerColumn], $owner->getIdMapping());
                    $targetId = $this->converter->canonicalize($raw[$targetColumn], $target->getIdMapping());
                } catch (ConversionException $e) {
                    throw new StorageException(sprintf('Join file "%s" (data row %d): %s', $file, $index + 1, $e->getMessage()), 0, $e);
                }
                if ($ownerId === null || $targetId === null) {
                    throw new StorageException(sprintf('Join file "%s" (data row %d) has an empty id.', $file, $index + 1));
                }
                $rows[] = ['raw' => $raw, 'owner' => $ownerId, 'target' => $targetId, 'file' => $file];
            }
            $files[$file] = [
                'header' => $csv->header,
                'extra' => array_values(array_diff($csv->header, $default)),
                'fingerprint' => $fingerprint,
            ];
        }

        return $this->joinTables[$key] = ['files' => $files, 'rows' => $rows, 'listing' => $listing];
    }

    private function joinAssociation(string $key): AssociationMapping
    {
        [$class, $field] = explode('::', $key);

        return $this->metadataFactory->getMetadataFor($class)->getAssociationMapping($field);
    }

    /**
     * Path of the file a new pair of a join directory is added to, checked.
     *
     * @param ClassMetadata<object> $owner
     */
    private function joinTargetFile(ClassMetadata $owner, AssociationMapping $association): string
    {
        if (!$association->joinDirectory) {
            return (string) $association->joinFile;
        }
        if ($association->joinNewFile === null) {
            throw PersistenceException::noJoinTargetFile($owner->className, $association->fieldName);
        }

        return $association->joinFile . '/' . $association->joinNewFile;
    }

    /**
     * Persists, recursively, the objects reachable through associations declared with cascade: ['persist'].
     */
    private function cascadePersist(): void
    {
        do {
            $added = false;
            foreach ($this->states as $state) {
                if ($state['state'] === self::STATE_REMOVED) {
                    continue;
                }
                $metadata = $this->metadata[$state['class']];
                $object = $this->identityMap[$state['class']][$state['id']];
                foreach ($metadata->associationMappings as $field => $association) {
                    if (!$association->cascadePersist) {
                        continue;
                    }
                    $value = $this->hydrator->getProperty($metadata->className, $object, $field);
                    $targets = match (true) {
                        $value instanceof Collection => $value->isInitialized() ? $value->toArray() : [],
                        $value === null => [],
                        default => [$value],
                    };
                    foreach ($targets as $target) {
                        if (!$target instanceof $association->targetEntity || isset($this->states[spl_object_id($target)])) {
                            continue;
                        }
                        $this->persist($this->metadataFactory->getMetadataFor($association->targetEntity), $target);
                        $added = true;
                    }
                }
            }
        } while ($added);
    }

    /**
     * Applies the onDelete rule of every to-one association that points to a removed object: refuse
     * (RESTRICT), set the reference to null (SET NULL) or remove the referencing object too (CASCADE).
     */
    private function processRemovals(): void
    {
        $queue = [];
        foreach ($this->states as $oid => $state) {
            if ($state['state'] === self::STATE_REMOVED) {
                $queue[] = $oid;
            }
        }

        $done = [];
        while ($queue !== []) {
            $oid = array_pop($queue);
            if (isset($done[$oid]) || !isset($this->states[$oid])) {
                continue;
            }
            $done[$oid] = true;
            $state = $this->states[$oid];
            $removed = $this->identityMap[$state['class']][$state['id']];

            foreach ($this->referencesTo($state['class']) as [$referrer, $association]) {
                foreach ($this->referrers($referrer, $association, $removed) as $object) {
                    $referrerOid = spl_object_id($object);
                    $referrerState = $this->states[$referrerOid];
                    if ($referrerState['state'] === self::STATE_REMOVED) {
                        continue;
                    }
                    switch ($association->onDelete) {
                        case JoinColumn::SET_NULL:
                            $this->hydrator->setProperty($referrer->className, $object, $association->fieldName, null);
                            break;
                        case JoinColumn::CASCADE:
                            if ($referrerState['state'] === self::STATE_NEW) {
                                $this->detach($referrerOid);
                            } else {
                                $this->fire(Events::PRE_REMOVE, $referrer, $object);
                                $this->states[$referrerOid]['state'] = self::STATE_REMOVED;
                                $queue[] = $referrerOid;
                            }
                            break;
                        default:
                            throw PersistenceException::stillReferenced($state['class'], $state['id'], $referrer->className, $referrerState['id'], $association->fieldName);
                    }
                }
            }
        }
    }

    /**
     * Owning to-one associations that point to the given class: those declared as the other side of an
     * inverse association of the class, and those of every entity already in use.
     *
     * @param class-string $className
     * @return list<array{0: ClassMetadata<object>, 1: AssociationMapping}>
     */
    private function referencesTo(string $className): array
    {
        $references = [];
        $metadata = $this->metadata[$className];
        foreach ($metadata->associationMappings as $association) {
            if ($association->isToOne() && !$association->isOwning()) {
                $referrer = $this->metadataFactory->getMetadataFor($association->targetEntity);
                $references[$referrer->className . '::' . $association->mappedBy] = [$referrer, $referrer->getAssociationMapping((string) $association->mappedBy)];
            } elseif ($association->type === AssociationMapping::ONE_TO_MANY) {
                $referrer = $this->metadataFactory->getMetadataFor($association->targetEntity);
                $references[$referrer->className . '::' . $association->mappedBy] = [$referrer, $referrer->getAssociationMapping((string) $association->mappedBy)];
            }
        }
        foreach ($this->metadata as $referrer) {
            foreach ($referrer->associationMappings as $association) {
                if ($association->joinMapping !== null && $association->targetEntity === $className) {
                    $references[$referrer->className . '::' . $association->fieldName] = [$referrer, $association];
                }
            }
        }

        return array_values($references);
    }

    /**
     * Objects whose association currently points to $target: rows of the file, and objects in memory.
     *
     * @param ClassMetadata<object> $referrer
     * @return list<object>
     */
    private function referrers(ClassMetadata $referrer, AssociationMapping $association, object $target): array
    {
        $candidates = $this->findBy($referrer, [$association->fieldName => $target]);
        foreach ($this->identityMap[$referrer->className] ?? [] as $object) {
            $candidates[] = $object;
        }

        $found = [];
        foreach ($candidates as $object) {
            if ($this->hydrator->getProperty($referrer->className, $object, $association->fieldName) === $target) {
                $found[spl_object_id($object)] = $object;
            }
        }

        return array_values($found);
    }

    /**
     * Join column cells of the owning to-one associations, from the object's current references.
     *
     * @param ClassMetadata<object> $metadata
     * @return array<string, string|null> column => target id
     */
    private function associationCells(ClassMetadata $metadata, object $object, string $id): array
    {
        $cells = [];
        foreach ($metadata->associationMappings as $field => $association) {
            if ($association->joinMapping === null) {
                continue;
            }
            $column = $association->joinMapping->columnName;
            $value = $this->hydrator->getProperty($metadata->className, $object, $field);
            if ($value === null) {
                if (!$association->nullable) {
                    throw PersistenceException::nullAssociation($metadata->className, $id, $field);
                }
                $cells[$column] = null;
                continue;
            }
            if (!$value instanceof $association->targetEntity) {
                throw PersistenceException::wrongTargetClass($metadata->className, $field, $association->targetEntity, $value);
            }
            $state = $this->states[spl_object_id($value)] ?? null;
            if ($state === null || $state['class'] !== $association->targetEntity || $state['state'] === self::STATE_REMOVED) {
                throw PersistenceException::unmanagedTarget($metadata->className, $id, $field, $association->targetEntity);
            }
            $cells[$column] = $state['id'];
        }

        return $cells;
    }

    /**
     * Compares each owning many-to-many collection that was loaded or modified to its join file, and
     * drops the rows of removed objects. Inverse sides are never written.
     *
     * @return array<string, array{directory: ?string, files: array<string, array{header: list<string>, fingerprint: string, rows: list<array{raw: array<string, string>, owner: string, target: string, file: string}>}>, delimiter: ?string, enclosure: ?string}>
     */
    private function computeJoinChanges(): array
    {
        $removed = [];
        foreach ($this->states as $state) {
            if ($state['state'] === self::STATE_REMOVED) {
                $removed[$state['class']][$state['id']] = true;
            }
        }

        $candidates = [];
        foreach ($this->metadata as $metadata) {
            foreach ($metadata->associationMappings as $association) {
                if ($association->type === AssociationMapping::MANY_TO_MANY && $association->isOwning()) {
                    $candidates[$metadata->className . '::' . $association->fieldName] = [$metadata, $association];
                }
            }
        }
        foreach (array_keys($removed) as $className) {
            foreach ($this->metadata[$className]->associationMappings as $association) {
                if ($association->type === AssociationMapping::MANY_TO_MANY && !$association->isOwning()) {
                    $owner = $this->metadataFactory->getMetadataFor($association->targetEntity);
                    $candidates[$owner->className . '::' . $association->mappedBy] = [$owner, $owner->getAssociationMapping((string) $association->mappedBy)];
                }
            }
        }

        $plans = [];
        foreach ($candidates as $key => [$owner, $association]) {
            $target = $this->metadataFactory->getMetadataFor($association->targetEntity);
            $removedOwners = $removed[$owner->className] ?? [];
            $removedTargets = $removed[$target->className] ?? [];

            /** @var array<string, list<string>> $desired owner id => target ids, for collections that were loaded or modified */
            $desired = [];
            foreach ($this->identityMap[$owner->className] ?? [] as $ownerId => $object) {
                $ownerId = (string) $ownerId;
                if ($this->states[spl_object_id($object)]['state'] === self::STATE_REMOVED) {
                    continue;
                }
                $collection = $this->hydrator->getProperty($owner->className, $object, $association->fieldName);
                if (!$collection instanceof Collection || !$collection->isInitialized()) {
                    continue;
                }
                $ids = [];
                foreach ($collection as $item) {
                    if (!$item instanceof $association->targetEntity) {
                        throw PersistenceException::wrongTargetClass($owner->className, $association->fieldName, $association->targetEntity, is_object($item) ? $item : new \stdClass());
                    }
                    $state = $this->states[spl_object_id($item)] ?? null;
                    if ($state === null || $state['class'] !== $target->className) {
                        throw PersistenceException::unmanagedTarget($owner->className, $ownerId, $association->fieldName, $target->className);
                    }
                    if ($state['state'] !== self::STATE_REMOVED) {
                        $ids[$state['id']] = $state['id'];
                    }
                }
                $desired[$ownerId] = array_values($ids);
            }
            if ($desired === [] && $removedOwners === [] && $removedTargets === []) {
                continue;
            }

            $table = $this->joinTable($owner, $association);
            $kept = [];
            $present = [];
            $dirty = [];
            foreach ($table['rows'] as $row) {
                if (isset($removedOwners[$row['owner']]) || isset($removedTargets[$row['target']])
                    || (isset($desired[$row['owner']]) && !in_array($row['target'], $desired[$row['owner']], true))) {
                    $dirty[$row['file']] = true;
                    continue;
                }
                $present[$row['owner']][$row['target']] = true;
                $kept[] = $row;
            }
            foreach ($desired as $ownerId => $targetIds) {
                foreach ($targetIds as $targetId) {
                    if (isset($present[$ownerId][$targetId])) {
                        continue;
                    }
                    $file = $this->joinTargetFile($owner, $association);
                    $extra = $table['files'][$file]['extra'] ?? [];
                    $kept[] = [
                        'raw' => array_fill_keys($extra, '') + [(string) $association->joinOwnerColumn => (string) $ownerId, (string) $association->joinTargetColumn => $targetId],
                        'owner' => (string) $ownerId,
                        'target' => $targetId,
                        'file' => $file,
                    ];
                    $dirty[$file] = true;
                }
            }

            if ($dirty !== []) {
                $files = [];
                foreach (array_keys($dirty) as $file) {
                    $files[$file] = [
                        'header' => $table['files'][$file]['header'] ?? [(string) $association->joinOwnerColumn, (string) $association->joinTargetColumn],
                        'fingerprint' => $table['files'][$file]['fingerprint'] ?? Fingerprint::MISSING,
                        'rows' => array_values(array_filter($kept, static fn (array $row): bool => $row['file'] === $file)),
                    ];
                }
                $plans[$key] = [
                    'directory' => $association->joinDirectory ? (string) $association->joinFile : null,
                    'files' => $files,
                    'delimiter' => $owner->delimiter,
                    'enclosure' => $owner->enclosure,
                ];
            }
        }

        return $plans;
    }

    /**
     * Canonical id, or null when the given value cannot be an id of this entity (e.g. "abc" for an int id).
     */
    private function canonicalId(ClassMetadata $metadata, mixed $id): ?string
    {
        if (!is_scalar($id) && !$id instanceof \BackedEnum) {
            throw new \InvalidArgumentException(sprintf('Identifier of entity "%s" must be a scalar, %s given.', $metadata->className, get_debug_type($id)));
        }

        try {
            return $this->converter->canonicalize($id, $metadata->getIdMapping());
        } catch (ConversionException) {
            return null;
        }
    }

    /**
     * @param ClassMetadata<object> $metadata
     * @param array<string, mixed>|Expression $criteria field => value (a list means "one of"), or an expression
     * @return list<int|string> ids of the matching rows, in file order
     */
    private function match(ClassMetadata $metadata, array|Expression $criteria): array
    {
        $table = $this->getTable($metadata);
        if (is_array($criteria)) {
            if ($criteria === []) {
                return $table->rows->ids();
            }
            $criteria = new Composite(Composite::AND, array_values(array_map(
                static fn (string $field, mixed $value): Comparison => new Comparison($field, is_array($value) ? Operator::IN : Operator::EQ, $value),
                array_keys($criteria),
                $criteria,
            )));
        }

        $predicate = $this->compile($metadata, $table, $criteria);
        $matching = [];
        foreach ($table->rows->ids() as $id) {
            if ($predicate((string) $id)) {
                $matching[] = $id;
            }
        }

        return $matching;
    }

    /**
     * Turns an expression into a predicate on row ids. Operands are normalized once here, columns are read once.
     *
     * @param ClassMetadata<object> $metadata
     * @return \Closure(string): bool
     */
    private function compile(ClassMetadata $metadata, Table $table, Expression $expression): \Closure
    {
        if ($expression instanceof Composite) {
            $parts = array_map(fn (Expression $e): \Closure => $this->compile($metadata, $table, $e), $expression->expressions);

            return match ($expression->type) {
                Composite::AND => static function (string $id) use ($parts): bool {
                    foreach ($parts as $part) {
                        if (!$part($id)) {
                            return false;
                        }
                    }

                    return true;
                },
                Composite::OR => static function (string $id) use ($parts): bool {
                    foreach ($parts as $part) {
                        if ($part($id)) {
                            return true;
                        }
                    }

                    return false;
                },
                Composite::NOT => count($parts) === 1
                    ? static fn (string $id): bool => !$parts[0]($id)
                    : throw QueryException::invalidExpression('NOT takes exactly one expression'),
                default => throw QueryException::invalidExpression(sprintf('unknown composite type "%s"', $expression->type)),
            };
        }

        if (!$expression instanceof Comparison) {
            throw QueryException::invalidExpression(sprintf('unsupported expression "%s"', get_debug_type($expression)));
        }

        $field = $expression->field;
        if (!$metadata->hasColumnMapping($field)) {
            throw QueryException::unknownField($metadata->className, $field);
        }
        $mapping = $metadata->columnMappings[$field];
        $association = $metadata->associationMappings[$field] ?? null;
        $operator = $expression->operator;

        switch ($operator) {
            case Operator::EQ:
            case Operator::NEQ:
            case Operator::IN:
            case Operator::NIN:
                $accepted = [];
                foreach (is_array($expression->value) ? $expression->value : [$expression->value] as $item) {
                    if ($association !== null && is_object($item) && !$item instanceof \BackedEnum) {
                        $item = $this->associationCriterion($metadata, $association, $item);
                    }
                    try {
                        $accepted[] = $this->converter->canonicalize($item, $mapping);
                    } catch (ConversionException $e) {
                        throw QueryException::invalidCriterion($metadata->className, $field, $e);
                    }
                }
                $column = $this->canonicalColumn($metadata, $table, $field);
                $negate = $operator === Operator::NEQ || $operator === Operator::NIN;

                return static fn (string $id): bool => in_array($column[$id], $accepted, true) !== $negate;

            case Operator::GT:
            case Operator::GTE:
            case Operator::LT:
            case Operator::LTE:
                if ($association !== null) {
                    throw QueryException::invalidOperator($metadata->className, $field, $operator->value, 'it is not applicable to an association');
                }
                try {
                    $canonical = $this->converter->canonicalize($expression->value, $mapping);
                    $operand = $canonical === null ? null : $this->converter->toPhp($canonical, $mapping);
                } catch (ConversionException $e) {
                    throw QueryException::invalidCriterion($metadata->className, $field, $e);
                }
                if ($operand === null) {
                    throw QueryException::invalidOperator($metadata->className, $field, $operator->value, 'the operand cannot be null');
                }
                $column = $this->valueColumn($metadata, $table, $field);

                return static function (string $id) use ($column, $operand, $operator): bool {
                    $cell = $column[$id];
                    if ($cell === null) {
                        return false;
                    }
                    $cmp = self::compareValues($cell, $operand);

                    return match ($operator) {
                        Operator::GT => $cmp > 0,
                        Operator::GTE => $cmp >= 0,
                        Operator::LT => $cmp < 0,
                        default => $cmp <= 0,
                    };
                };

            default: // CONTAINS, STARTS_WITH, ENDS_WITH
                if ($association !== null) {
                    throw QueryException::invalidOperator($metadata->className, $field, $operator->value, 'it is not applicable to an association');
                }
                if (!is_string($expression->value)) {
                    throw QueryException::invalidOperator($metadata->className, $field, $operator->value, 'the operand must be a string');
                }
                $text = $expression->value;
                $column = $this->canonicalColumn($metadata, $table, $field);

                return static function (string $id) use ($column, $text, $operator): bool {
                    $cell = $column[$id];
                    if ($cell === null) {
                        return false;
                    }

                    return match ($operator) {
                        Operator::CONTAINS => str_contains($cell, $text),
                        Operator::STARTS_WITH => str_starts_with($cell, $text),
                        default => str_ends_with($cell, $text),
                    };
                };
        }
    }

    /**
     * Order of two non-null PHP values of a field; enums compare by backing value.
     */
    private static function compareValues(mixed $x, mixed $y): int
    {
        return $x instanceof \BackedEnum ? $x->value <=> $y->value : $x <=> $y;
    }

    /**
     * Id of an object given as criterion for an association.
     *
     * @param ClassMetadata<object> $metadata
     */
    private function associationCriterion(ClassMetadata $metadata, AssociationMapping $association, object $item): string
    {
        if (!$item instanceof $association->targetEntity) {
            throw QueryException::invalidAssociationValue($metadata->className, $association->fieldName, sprintf('expected "%s", "%s" given', $association->targetEntity, $item::class));
        }

        return $this->hydrator->extractId($this->metadataFactory->getMetadataFor($association->targetEntity), $item)
            ?? throw QueryException::invalidAssociationValue($metadata->className, $association->fieldName, 'the object has no identifier yet');
    }

    /**
     * Stable sort on converted PHP values; nulls come first in ascending order.
     *
     * @param list<int|string> $ids
     * @param array<string, string> $orderBy
     * @return list<int|string>
     */
    private function sort(ClassMetadata $metadata, array $ids, array $orderBy): array
    {
        $table = $this->getTable($metadata);
        $order = [];
        foreach ($orderBy as $field => $direction) {
            if (!$metadata->hasColumnMapping($field)) {
                throw QueryException::unknownField($metadata->className, $field);
            }
            $order[$field] = match (strtoupper($direction)) {
                'ASC' => 1,
                'DESC' => -1,
                default => throw QueryException::invalidDirection($field, $direction),
            };
        }

        $values = [];
        foreach (array_keys($order) as $field) {
            $values[$field] = $this->valueColumn($metadata, $table, $field);
        }

        usort($ids, static function (int|string $a, int|string $b) use ($order, $values): int {
            foreach ($order as $field => $sign) {
                $x = $values[$field][$a];
                $y = $values[$field][$b];
                $cmp = match (true) {
                    $x === null || $y === null => ($x !== null) <=> ($y !== null),
                    default => self::compareValues($x, $y),
                };
                if ($cmp !== 0) {
                    return $cmp * $sign;
                }
            }

            return 0;
        });

        return $ids;
    }
}
