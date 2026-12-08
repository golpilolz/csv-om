<?php

declare(strict_types=1);

namespace Golpilolz\CsvOm\Tests\Om;

use Golpilolz\CsvOm\Exception\ConversionException;
use Golpilolz\CsvOm\Exception\StorageException;
use Golpilolz\CsvOm\Om\ObjectManager;
use Golpilolz\CsvOm\Storage\CsvStorage;
use Golpilolz\CsvOm\Tests\CsvDirectoryTrait;
use Golpilolz\CsvOm\Tests\Fixtures\Entity\Author;
use Golpilolz\CsvOm\Tests\Fixtures\Entity\Member;
use Golpilolz\CsvOm\Tests\Fixtures\Entity\Priority;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

/**
 * The scan of a file (ids, row offsets, mapped cells) cached across object managers, i.e. across requests.
 */
final class ScanCacheTest extends TestCase
{
    use CsvDirectoryTrait;

    private const string AUTHORS = "id,name,birth_date,priority\n1,Ursula,1929-10-21,\n2,Frank,,2\n";

    private ArrayAdapter $pool;

    protected function setUp(): void
    {
        $this->createCsvDirectory();
        $this->putCsv('author.csv', self::AUTHORS);
        // Values are stored serialized by default ($storeSerialized in 7.4, renamed $deepClone in 8.x: don't name it),
        // so a scan that doesn't survive serialize() fails here as it would in a real pool.
        $this->pool = new ArrayAdapter();
    }

    protected function tearDown(): void
    {
        $this->removeCsvDirectory();
    }

    private function om(int $maxCachedCells = 1000): ObjectManager
    {
        return new ObjectManager(new CsvStorage($this->dir), maxCachedCells: $maxCachedCells, cache: $this->pool);
    }

    /** @return list<string> */
    private function names(ObjectManager $om): array
    {
        return array_map(static fn (Author $a): string => $a->getName(), $om->getRepository(Author::class)->findBy([], ['id' => 'ASC']));
    }

    /** @return array<string, mixed> key => cached scan */
    private function scans(): array
    {
        // getValues() also lists the misses, as null.
        return array_filter($this->pool->getValues(), static fn (mixed $v): bool => $v !== null);
    }

    public function testUnchangedFileIsServedFromTheCache(): void
    {
        self::assertSame(['Ursula', 'Frank'], $this->names($this->om()));
        self::assertCount(1, $this->scans());

        // Tamper with the cached scan: a second object manager (next request) must use it instead of the file.
        $key = array_key_first($this->scans());
        $scan = unserialize($this->scans()[$key]);
        $scan['cells'][0]['name'] = 'From cache';
        $this->pool->save($this->pool->getItem($key)->set($scan));

        self::assertSame(['From cache', 'Frank'], $this->names($this->om()));
    }

    public function testFileChangedWithSameSizeAndTimeIsReadAgain(): void
    {
        self::assertSame(['Ursula', 'Frank'], $this->names($this->om()));

        // Same size, same modification time: the fingerprint cannot tell, the content hash does.
        $path = $this->dir . '/author.csv';
        $mtime = (int) filemtime($path);
        file_put_contents($path, str_replace('Frank', 'Frida', self::AUTHORS));
        touch($path, $mtime);
        clearstatcache();

        self::assertSame(['Ursula', 'Frida'], $this->names($this->om()));
        self::assertCount(2, $this->scans());
    }

    public function testAddedBomIsReadAgain(): void
    {
        $this->names($this->om());
        $this->putCsv('author.csv', "\xEF\xBB\xBF" . self::AUTHORS); // same rows, offsets shifted by 3 bytes

        $om = $this->om();
        self::assertSame(['Ursula', 'Frank'], $this->names($om));
        self::assertCount(2, $this->scans());
        self::assertSame('Frank', $om->getUnitOfWork()->getOriginalRow($om->getClassMetadata(Author::class), 2)['name'], 'whole rows are read at the right offsets');
    }

    public function testFileOverTheBudgetIsNotCached(): void
    {
        // 2 rows x 4 mapped columns = 8 cells.
        self::assertSame(['Ursula', 'Frank'], $this->names($this->om(7)));
        self::assertSame(['Ursula', 'Frank'], $this->names($this->om(0)));
        self::assertSame([], $this->scans());

        $this->names($this->om(8));
        self::assertCount(1, $this->scans());
    }

    public function testInvalidFileIsNotCachedAndFailsEveryTime(): void
    {
        $this->putCsv('author.csv', "id,name,birth_date,priority\n1,a,,\n2,b,21/10/1929,\n");

        foreach ([1, 2] as $request) {
            try {
                $this->names($this->om());
                self::fail('Expected a ConversionException on request ' . $request);
            } catch (ConversionException) {
            }
        }
        self::assertSame([], $this->scans());
    }

    public function testDuplicateIdAcrossCachedFilesIsStillReported(): void
    {
        $this->putCsv('members/a.csv', "id,name\n1,Ann\n");
        $this->putCsv('members/b.csv', "id,name\n2,Bob\n");
        self::assertCount(2, $this->om()->getRepository(Member::class)->findAll());
        self::assertCount(2, $this->scans(), 'one scan per file');

        // b.csv now repeats a.csv's id; a.csv's scan comes from the cache.
        $this->putCsv('members/b.csv', "id,name\n1,Bob\n");

        $this->expectException(StorageException::class);
        $this->expectExceptionMessage('has duplicate id "1" (data row 1), already in "members/a.csv"');
        $this->om()->getRepository(Member::class)->findAll();
    }

    public function testFlushedFileIsReadAgain(): void
    {
        $om = $this->om();
        $om->find(Author::class, 2)->priority = Priority::High;
        $om->flush();

        self::assertSame(Priority::High, $this->om()->find(Author::class, 2)->priority);
    }
}
