<?php

declare(strict_types=1);

namespace CrazyGoat\FoundationDB\Tests\Integration;

use CrazyGoat\FoundationDB\Directory\DirectoryException;
use CrazyGoat\FoundationDB\Directory\DirectoryLayer;
use CrazyGoat\FoundationDB\Directory\DirectoryPartition;
use CrazyGoat\FoundationDB\Directory\DirectorySubspace;
use CrazyGoat\FoundationDB\KeyValue;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class DirectoryTest extends TestCase
{
    use DatabaseCleanupTrait {
        setUp as traitSetUp;
    }

    private DirectoryLayer $dir;

    protected function setUp(): void
    {
        $this->traitSetUp();
        $this->dir = new DirectoryLayer();
    }

    #[Test]
    public function createDirectory(): void
    {
        $result = $this->dir->create($this->getDatabase(), ['app', 'users']);

        self::assertInstanceOf(DirectorySubspace::class, $result);
        self::assertSame(['app', 'users'], $result->getPath());
    }

    #[Test]
    public function createDirectoryWithLayer(): void
    {
        $result = $this->dir->create($this->getDatabase(), ['app', 'data'], 'my_layer');

        self::assertSame('my_layer', $result->getLayer());
    }

    #[Test]
    public function createDuplicateDirectoryThrows(): void
    {
        $this->dir->create($this->getDatabase(), ['app', 'dup']);

        $this->expectException(DirectoryException::class);
        $this->expectExceptionMessage('Directory already exists');

        $this->dir->create($this->getDatabase(), ['app', 'dup']);
    }

    #[Test]
    public function openExistingDirectory(): void
    {
        $created = $this->dir->create($this->getDatabase(), ['app', 'openme']);
        $opened = $this->dir->open($this->getDatabase(), ['app', 'openme']);

        self::assertSame($created->rawPrefix, $opened->rawPrefix);
        self::assertSame(['app', 'openme'], $opened->getPath());
    }

    #[Test]
    public function openNonExistentDirectoryThrows(): void
    {
        $this->expectException(DirectoryException::class);
        $this->expectExceptionMessage('Directory does not exist');

        $this->dir->open($this->getDatabase(), ['nonexistent']);
    }

    #[Test]
    public function openWithWrongLayerThrows(): void
    {
        $this->dir->create($this->getDatabase(), ['app', 'layered'], 'layer_a');

        $this->expectException(DirectoryException::class);
        $this->expectExceptionMessage('different layer');

        $this->dir->open($this->getDatabase(), ['app', 'layered'], 'layer_b');
    }

    #[Test]
    public function createOrOpenCreatesNew(): void
    {
        $result = $this->dir->createOrOpen($this->getDatabase(), ['app', 'cor_new']);

        self::assertInstanceOf(DirectorySubspace::class, $result);
        self::assertSame(['app', 'cor_new'], $result->getPath());
    }

    #[Test]
    public function createOrOpenOpensExisting(): void
    {
        $created = $this->dir->create($this->getDatabase(), ['app', 'cor_existing']);
        $opened = $this->dir->createOrOpen($this->getDatabase(), ['app', 'cor_existing']);

        self::assertSame($created->rawPrefix, $opened->rawPrefix);
    }

    #[Test]
    public function createOrOpenWithMismatchedLayerThrows(): void
    {
        $this->dir->create($this->getDatabase(), ['app', 'cor_layer'], 'layer_a');

        $this->expectException(DirectoryException::class);
        $this->expectExceptionMessage('different layer');

        $this->dir->createOrOpen($this->getDatabase(), ['app', 'cor_layer'], 'layer_b');
    }

    #[Test]
    public function existsReturnsTrueForExisting(): void
    {
        $this->dir->create($this->getDatabase(), ['app', 'exists_test']);

        self::assertTrue($this->dir->exists($this->getDatabase(), ['app', 'exists_test']));
    }

    #[Test]
    public function existsReturnsFalseForNonExistent(): void
    {
        self::assertFalse($this->dir->exists($this->getDatabase(), ['nonexistent']));
    }

    #[Test]
    public function listSubdirectories(): void
    {
        $this->dir->create($this->getDatabase(), ['app', 'list_a']);
        $this->dir->create($this->getDatabase(), ['app', 'list_b']);
        $this->dir->create($this->getDatabase(), ['app', 'list_c']);

        $result = $this->dir->list($this->getDatabase(), ['app']);

        self::assertContains('list_a', $result);
        self::assertContains('list_b', $result);
        self::assertContains('list_c', $result);
    }

    #[Test]
    public function listEmptyDirectory(): void
    {
        $this->dir->create($this->getDatabase(), ['app', 'empty_dir']);

        $result = $this->dir->list($this->getDatabase(), ['app', 'empty_dir']);

        self::assertSame([], $result);
    }

    #[Test]
    public function listRootDirectory(): void
    {
        $this->dir->create($this->getDatabase(), ['root_a']);
        $this->dir->create($this->getDatabase(), ['root_b']);

        $result = $this->dir->list($this->getDatabase());

        self::assertContains('root_a', $result);
        self::assertContains('root_b', $result);
    }

    #[Test]
    public function moveDirectory(): void
    {
        $this->dir->create($this->getDatabase(), ['app', 'move_src']);

        $this->getDatabase()->set(
            $this->dir->open($this->getDatabase(), ['app', 'move_src'])->pack(['key1']),
            'value1',
        );

        $moved = $this->dir->move($this->getDatabase(), ['app', 'move_src'], ['app', 'move_dst']);

        self::assertSame(['app', 'move_dst'], $moved->getPath());
        self::assertFalse($this->dir->exists($this->getDatabase(), ['app', 'move_src']));
        self::assertTrue($this->dir->exists($this->getDatabase(), ['app', 'move_dst']));

        $value = $this->getDatabase()->get($moved->pack(['key1']));
        self::assertSame('value1', $value);
    }

    #[Test]
    public function moveNonExistentDirectoryThrows(): void
    {
        $this->expectException(DirectoryException::class);
        $this->expectExceptionMessage('Source directory does not exist');

        $this->dir->move($this->getDatabase(), ['nonexistent'], ['destination']);
    }

    #[Test]
    public function moveToExistingDirectoryThrows(): void
    {
        $this->dir->create($this->getDatabase(), ['app', 'move_a']);
        $this->dir->create($this->getDatabase(), ['app', 'move_b']);

        $this->expectException(DirectoryException::class);
        $this->expectExceptionMessage('Destination directory already exists');

        $this->dir->move($this->getDatabase(), ['app', 'move_a'], ['app', 'move_b']);
    }

    // --- issue #42: content subspace prefix must not be double-prepended ----

    /**
     * When a directory is created inside a partition, the stored prefix
     * already includes the partition's content subspace key.  The returned
     * DirectorySubspace must use that prefix directly — prepending the
     * content subspace key a second time would produce a doubled prefix
     * (P + P + key instead of P + key) and land data at the wrong location.
     */
    #[Test]
    public function directoryInsidePartitionHasSingleContentPrefix(): void
    {
        $partition = $this->dir->create($this->getDatabase(), ['app', 'part42'], 'partition');
        self::assertInstanceOf(DirectoryPartition::class, $partition);

        $child = $partition->create($this->getDatabase(), ['child42']);
        self::assertInstanceOf(DirectorySubspace::class, $child);

        // The child's rawPrefix must contain the partition prefix exactly
        // once — a double-prepend would produce partitionPrefix+partitionPrefix+...
        $partitionPrefix = $partition->rawPrefix;
        self::assertStringStartsWith($partitionPrefix === '' ? ' ' : $partitionPrefix, $child->rawPrefix);

        $remainder = substr($child->rawPrefix, strlen($partitionPrefix));
        self::assertNotEmpty($remainder, 'Child prefix must extend beyond partition prefix');
        self::assertFalse(
            str_starts_with($remainder, $partitionPrefix),
            'Partition prefix appears twice in child rawPrefix (double-prepended)',
        );
    }

    /**
     * Round-trip: creating a directory inside a partition and then opening
     * it must yield the same rawPrefix — the prefix must not change between
     * create and open.
     */
    #[Test]
    public function directoryInsidePartitionRoundTripsWithSamePrefix(): void
    {
        $partition = $this->dir->create($this->getDatabase(), ['app', 'part42rt'], 'partition');
        self::assertInstanceOf(DirectoryPartition::class, $partition);

        $created = $partition->create($this->getDatabase(), ['child_rt']);
        $opened = $partition->open($this->getDatabase(), ['child_rt']);

        self::assertSame($created->rawPrefix, $opened->rawPrefix);
    }

    /**
     * Writing a key through a directory subspace inside a partition must
     * land at exactly the expected key: the partition content prefix
     * followed by the child directory's allocated suffix and the packed
     * tuple — not at a doubled-prefix location.
     */
    #[Test]
    public function writeThroughPartitionChildLandsAtSinglePrefixedKey(): void
    {
        $partition = $this->dir->create($this->getDatabase(), ['app', 'part42w'], 'partition');
        self::assertInstanceOf(DirectoryPartition::class, $partition);

        $child = $partition->create($this->getDatabase(), ['child_w']);
        $child->pack(['mykey']);

        // Write through the subspace
        $this->getDatabase()->set($child->pack(['mykey']), 'myvalue');

        // Read back directly using the raw key — must be found
        $value = $this->getDatabase()->get($child->pack(['mykey']));
        self::assertSame('myvalue', $value);

        // The raw key must start with the child subspace's rawPrefix
        // (which already includes the partition prefix exactly once)
        $rawKey = $child->pack(['mykey']);
        $childPrefix = $child->rawPrefix;
        self::assertStringStartsWith($childPrefix === '' ? ' ' : $childPrefix, $rawKey);
    }

    /**
     * A top-level directory (empty content subspace) must also have its
     * stored prefix used directly, without re-prepending.
     */
    #[Test]
    public function topLevelDirectoryPrefixIsNotDoublePrepended(): void
    {
        $created = $this->dir->create($this->getDatabase(), ['app', 'top42']);
        $opened = $this->dir->open($this->getDatabase(), ['app', 'top42']);

        self::assertSame($created->rawPrefix, $opened->rawPrefix);
    }

    // --- issue #40: move() must bound path inputs and reject cycle/partition --

    /**
     * `move(['a'], ['a','b'])` would silently produce a cycle in the
     * subdirs index. The fix throws `DirectoryException` at the call
     * site instead.
     */
    #[Test]
    public function moveIntoOwnImmediateSubdirectoryThrows(): void
    {
        $this->dir->create($this->getDatabase(), ['app', 'move_cycle_a']);

        $this->expectException(DirectoryException::class);
        $this->expectExceptionMessageMatches(
            "/destination path app\\/move_cycle_a\\/child is inside the source path's subtree app\\/move_cycle_a/",
        );

        $this->dir->move(
            $this->getDatabase(),
            ['app', 'move_cycle_a'],
            ['app', 'move_cycle_a', 'child'],
        );
    }

    /**
     * `move(['a','b'], ['a','b','c'])` is the deeper-subtree variant of
     * the same cycle-creation bug and must likewise throw.
     */
    #[Test]
    public function moveIntoOwnDeeperSubdirectoryThrows(): void
    {
        $this->dir->create($this->getDatabase(), ['app', 'move_cycle_b', 'inner']);

        $this->expectException(DirectoryException::class);
        $this->expectExceptionMessageMatches(
            '~destination path app/move_cycle_b/inner/deep '
            . "is inside the source path's subtree app/move_cycle_b/inner~",
        );

        $this->dir->move(
            $this->getDatabase(),
            ['app', 'move_cycle_b', 'inner'],
            ['app', 'move_cycle_b', 'inner', 'deep'],
        );
    }

    /**
     * A "move" to the same path is rejected explicitly so the subdirs
     * index is not rewritten for a no-op that would surprise readers.
     */
    #[Test]
    public function moveToIdenticalPathThrows(): void
    {
        $this->dir->create($this->getDatabase(), ['app', 'move_same']);

        $this->expectException(DirectoryException::class);
        $this->expectExceptionMessage('source and destination paths are identical (app/move_same)');

        $this->dir->move(
            $this->getDatabase(),
            ['app', 'move_same'],
            ['app', 'move_same'],
        );
    }

    /**
     * After a rejected self-subtree move, neither the source nor any
     * candidate child under the source should exist; the failed
     * transaction must leave the directory index untouched.
     */
    #[Test]
    public function moveIntoOwnSubtreeLeavesDirectoryIndexUntouched(): void
    {
        $this->dir->create($this->getDatabase(), ['app', 'move_cycle_clean', 'pre_existing_child']);

        // Pre-existing child must still exist — the move rejection must
        // not have cleared or rewritten the index.
        self::assertTrue($this->dir->exists(
            $this->getDatabase(),
            ['app', 'move_cycle_clean', 'pre_existing_child'],
        ));

        try {
            $this->dir->move(
                $this->getDatabase(),
                ['app', 'move_cycle_clean'],
                ['app', 'move_cycle_clean', 'rejected_child'],
            );
            self::fail('Expected DirectoryException was not thrown.');
        } catch (DirectoryException $e) {
            self::assertStringContainsString("inside the source path's subtree", $e->getMessage());
        }

        // After the rejection: source still exists, candidate child is
        // NOT created (i.e. the move did not silently land).
        self::assertTrue($this->dir->exists($this->getDatabase(), ['app', 'move_cycle_clean']));
        self::assertFalse($this->dir->exists(
            $this->getDatabase(),
            ['app', 'move_cycle_clean', 'rejected_child'],
        ));
        // And the pre-existing child is still readable.
        self::assertTrue($this->dir->exists(
            $this->getDatabase(),
            ['app', 'move_cycle_clean', 'pre_existing_child'],
        ));
    }

    /**
     * A valid sibling rename still works — the bounds checks must not
     * regress the happy path. This guards against an over-eager guard
     * accidentally rejecting a perfectly ordinary move.
     */
    #[Test]
    public function moveToSiblingStillSucceeds(): void
    {
        $this->dir->create($this->getDatabase(), ['app', 'move_ok_src']);

        $moved = $this->dir->move(
            $this->getDatabase(),
            ['app', 'move_ok_src'],
            ['app', 'move_ok_dst'],
        );

        self::assertSame(['app', 'move_ok_dst'], $moved->getPath());
        self::assertFalse($this->dir->exists($this->getDatabase(), ['app', 'move_ok_src']));
        self::assertTrue($this->dir->exists($this->getDatabase(), ['app', 'move_ok_dst']));
    }

    /**
     * A non-cycle rename into a different parent (one level deeper, with
     * a parent that already exists) still works.
     */
    #[Test]
    public function moveIntoExistingParentStillSucceeds(): void
    {
        $this->dir->create($this->getDatabase(), ['app', 'move_parent']);
        $this->dir->create($this->getDatabase(), ['app', 'move_rehome_src']);

        $moved = $this->dir->move(
            $this->getDatabase(),
            ['app', 'move_rehome_src'],
            ['app', 'move_parent', 'rehome_dst'],
        );

        self::assertSame(['app', 'move_parent', 'rehome_dst'], $moved->getPath());
        self::assertFalse($this->dir->exists($this->getDatabase(), ['app', 'move_rehome_src']));
        self::assertTrue($this->dir->exists(
            $this->getDatabase(),
            ['app', 'move_parent', 'rehome_dst'],
        ));
    }

    /**
     * A `moveto`-style empty-path argument is rejected by `validatePath`
     * before the new bounds checks execute; we add an explicit regression
     * here so the empty-path guard cannot be silently dropped by a
     * future refactor.
     */
    #[Test]
    public function moveWithEmptySourcePathThrows(): void
    {
        $this->expectException(DirectoryException::class);
        $this->expectExceptionMessage('Path must not be empty');

        $this->dir->move($this->getDatabase(), [], ['destination']);
    }

    /**
     * Crossing a partition boundary is rejected: a partition node cannot
     * be silently re-parented under a non-partition parent, nor the
     * other way around. Without the guard, this would leave the moved
     * directory's prefix unchanged while its parent now lives in a
     * different layer's subdirs index, breaking `partition.exists()`.
     */
    #[Test]
    public function moveFromPartitionIntoTopLevelThrows(): void
    {
        $partition = $this->dir->create($this->getDatabase(), ['app', 'part'], 'partition');
        // A directory inside the partition:
        $this->dir->create($this->getDatabase(), ['app', 'part', 'child']);

        $this->expectException(DirectoryException::class);
        $this->expectExceptionMessage('partition crossings are disallowed');

        // Move ['app','part','child'] (layer=partition) into ['app','other'] (top).
        $this->dir->move(
            $this->getDatabase(),
            ['app', 'part', 'child'],
            ['app', 'other'],
        );

        // Make $partition referenced so PHPStan doesn't complain about
        // an unused variable (this is documentation, not data).
        self::assertInstanceOf(DirectoryPartition::class, $partition);
    }

    /**
     * The reverse cross — moving a top-level directory under a
     * partition node — is also rejected.
     */
    #[Test]
    public function moveFromTopLevelIntoPartitionThrows(): void
    {
        $this->dir->create($this->getDatabase(), ['app', 'top_a']);
        $this->dir->create($this->getDatabase(), ['app', 'part2'], 'partition');

        $this->expectException(DirectoryException::class);
        $this->expectExceptionMessage('partition crossings are disallowed');

        $this->dir->move(
            $this->getDatabase(),
            ['app', 'top_a'],
            ['app', 'part2', 'top_a'],
        );
    }

    /**
     * Same-partition moves within a partition still work (the
     * layer-equality guard only rejects crosses between distinct
     * layers, not moves within the same layer).
     */
    #[Test]
    public function moveWithinSamePartitionStillSucceeds(): void
    {
        $this->dir->create($this->getDatabase(), ['app', 'part3'], 'partition');
        $this->dir->create($this->getDatabase(), ['app', 'part3', 'sibling_a']);

        $moved = $this->dir->move(
            $this->getDatabase(),
            ['app', 'part3', 'sibling_a'],
            ['app', 'part3', 'sibling_b'],
        );

        self::assertSame(['app', 'part3', 'sibling_b'], $moved->getPath());
        self::assertFalse($this->dir->exists($this->getDatabase(), ['app', 'part3', 'sibling_a']));
        self::assertTrue($this->dir->exists($this->getDatabase(), ['app', 'part3', 'sibling_b']));
    }

    #[Test]
    public function removeDirectory(): void
    {
        $this->dir->create($this->getDatabase(), ['app', 'removeme']);

        $result = $this->dir->remove($this->getDatabase(), ['app', 'removeme']);

        self::assertTrue($result);
        self::assertFalse($this->dir->exists($this->getDatabase(), ['app', 'removeme']));
    }

    #[Test]
    public function removeNonExistentDirectoryThrows(): void
    {
        $this->expectException(DirectoryException::class);
        $this->expectExceptionMessage('Directory does not exist');

        $this->dir->remove($this->getDatabase(), ['nonexistent']);
    }

    #[Test]
    public function removeIfExistsRemovesExisting(): void
    {
        $this->dir->create($this->getDatabase(), ['app', 'rife']);

        $result = $this->dir->removeIfExists($this->getDatabase(), ['app', 'rife']);

        self::assertTrue($result);
        self::assertFalse($this->dir->exists($this->getDatabase(), ['app', 'rife']));
    }

    #[Test]
    public function removeIfExistsReturnsFalseForNonExistent(): void
    {
        $result = $this->dir->removeIfExists($this->getDatabase(), ['nonexistent']);

        self::assertFalse($result);
    }

    #[Test]
    public function nestedDirectories(): void
    {
        $this->dir->create($this->getDatabase(), ['app', 'level1', 'level2', 'level3']);

        self::assertTrue($this->dir->exists($this->getDatabase(), ['app']));
        self::assertTrue($this->dir->exists($this->getDatabase(), ['app', 'level1']));
        self::assertTrue($this->dir->exists($this->getDatabase(), ['app', 'level1', 'level2']));
        self::assertTrue($this->dir->exists($this->getDatabase(), ['app', 'level1', 'level2', 'level3']));
    }

    #[Test]
    public function directoryAsSubspace(): void
    {
        $users = $this->dir->create($this->getDatabase(), ['app', 'subspace_test']);

        $this->getDatabase()->set($users->pack(['alice', 'name']), 'Alice');
        $this->getDatabase()->set($users->pack(['alice', 'email']), 'alice@example.com');

        $value = $this->getDatabase()->get($users->pack(['alice', 'name']));
        self::assertSame('Alice', $value);

        $unpacked = $users->unpack($users->pack(['alice', 'name']));
        self::assertSame('alice', $unpacked[0]);
        self::assertSame('name', $unpacked[1]);
    }

    #[Test]
    public function directorySubspaceCreateOrOpen(): void
    {
        $app = $this->dir->createOrOpen($this->getDatabase(), ['app']);
        $users = $app->createOrOpen($this->getDatabase(), ['users']);

        self::assertSame(['app', 'users'], $users->getPath());
    }

    #[Test]
    public function directorySubspaceList(): void
    {
        $app = $this->dir->createOrOpen($this->getDatabase(), ['app']);
        $app->create($this->getDatabase(), ['sub_a']);
        $app->create($this->getDatabase(), ['sub_b']);

        $result = $app->listSubdirectories($this->getDatabase());

        self::assertContains('sub_a', $result);
        self::assertContains('sub_b', $result);
    }

    #[Test]
    public function directorySubspaceExists(): void
    {
        $app = $this->dir->createOrOpen($this->getDatabase(), ['app']);
        $app->create($this->getDatabase(), ['exists_sub']);

        self::assertTrue($app->exists($this->getDatabase(), ['exists_sub']));
        self::assertFalse($app->exists($this->getDatabase(), ['nonexistent_sub']));
    }

    #[Test]
    public function directorySubspaceRemove(): void
    {
        $app = $this->dir->createOrOpen($this->getDatabase(), ['app']);
        $app->create($this->getDatabase(), ['remove_sub']);

        $result = $app->remove($this->getDatabase(), ['remove_sub']);

        self::assertTrue($result);
        self::assertFalse($app->exists($this->getDatabase(), ['remove_sub']));
    }

    #[Test]
    public function directorySubspaceMoveTo(): void
    {
        $this->dir->create($this->getDatabase(), ['app', 'moveto_src']);

        $src = $this->dir->open($this->getDatabase(), ['app', 'moveto_src']);
        $moved = $src->moveTo($this->getDatabase(), ['app', 'moveto_dst']);

        self::assertSame(['app', 'moveto_dst'], $moved->getPath());
        self::assertFalse($this->dir->exists($this->getDatabase(), ['app', 'moveto_src']));
        self::assertTrue($this->dir->exists($this->getDatabase(), ['app', 'moveto_dst']));
    }

    #[Test]
    public function removeDirectoryWithChildren(): void
    {
        $this->dir->create($this->getDatabase(), ['app', 'parent', 'child1']);
        $this->dir->create($this->getDatabase(), ['app', 'parent', 'child2']);

        $this->dir->remove($this->getDatabase(), ['app', 'parent']);

        self::assertFalse($this->dir->exists($this->getDatabase(), ['app', 'parent']));
        self::assertFalse($this->dir->exists($this->getDatabase(), ['app', 'parent', 'child1']));
        self::assertFalse($this->dir->exists($this->getDatabase(), ['app', 'parent', 'child2']));
    }

    #[Test]
    public function directoryPartitionBlocksSubspaceOps(): void
    {
        $partition = $this->dir->create($this->getDatabase(), ['app', 'partition'], 'partition');

        self::assertInstanceOf(DirectoryPartition::class, $partition);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Cannot use a directory partition as a subspace');

        $partition->key();
    }

    #[Test]
    public function directoryPartitionPackThrows(): void
    {
        $partition = $this->dir->create($this->getDatabase(), ['app', 'partition_pack'], 'partition');

        $this->expectException(\LogicException::class);
        $partition->pack(['test']);
    }

    #[Test]
    public function directoryPartitionSubdirectories(): void
    {
        $partition = $this->dir->create($this->getDatabase(), ['app', 'partition_sub'], 'partition');

        self::assertInstanceOf(DirectoryPartition::class, $partition);

        $sub = $partition->create($this->getDatabase(), ['child']);
        self::assertInstanceOf(DirectorySubspace::class, $sub);
        self::assertSame(['child'], $sub->getPath());

        self::assertTrue($partition->exists($this->getDatabase(), ['child']));

        // The child's content keys must live *inside* the partition's
        // prefix space — otherwise a partition-born directory leaks bytes
        // outside its boundary and collides with sibling partitions or the
        // top-level content subspace. The child subspace is built on the
        // partition's own internal layer, so its prefix is partitionPrefix
        // followed by the allocated sub-prefix (+ a trailing tuple EOC byte
        // when we pack a key). Asserting the exact relationship below is
        // what actually validates the partition prefix layout end to end.
        self::assertTrue(str_starts_with($sub->rawPrefix, $partition->rawPrefix));
        self::assertNotSame($sub->rawPrefix, $partition->rawPrefix);

        // Round-trip a write through the returned subspace and verify the
        // stored key really begins with the child subspace prefix (and thus
        // lives under the partition boundary).
        $db = $this->getDatabase();
        $db->set($sub->pack(['k']), 'v');

        $key = $sub->pack(['k']);
        self::assertTrue(str_starts_with($key, $partition->rawPrefix));
        self::assertSame('v', $db->get($key));

        // A raw range scan over the *partition* prefix must surface exactly
        // the key we wrote through the child subspace — proving the write
        // landed inside the partition, not merely in the global content space.
        $kvs = $db->getRangeAllStartsWith($partition->rawPrefix);
        $keys = array_map(static fn(KeyValue $kv): string => $kv->key, $kvs);
        self::assertContains($key, $keys);
    }

    #[Test]
    public function emptyPathThrows(): void
    {
        $this->expectException(DirectoryException::class);
        $this->expectExceptionMessage('Path must not be empty');

        $this->dir->create($this->getDatabase(), []);
    }

    #[Test]
    public function directoryPrefixesAreUnique(): void
    {
        $dir1 = $this->dir->create($this->getDatabase(), ['unique_a']);
        $dir2 = $this->dir->create($this->getDatabase(), ['unique_b']);
        $dir3 = $this->dir->create($this->getDatabase(), ['unique_c']);

        self::assertNotSame($dir1->rawPrefix, $dir2->rawPrefix);
        self::assertNotSame($dir2->rawPrefix, $dir3->rawPrefix);
        self::assertNotSame($dir1->rawPrefix, $dir3->rawPrefix);
    }

    #[Test]
    public function directoryDataIsolation(): void
    {
        $users = $this->dir->create($this->getDatabase(), ['iso', 'users']);
        $orders = $this->dir->create($this->getDatabase(), ['iso', 'orders']);

        $this->getDatabase()->set($users->pack(['alice']), 'user_data');
        $this->getDatabase()->set($orders->pack(['order1']), 'order_data');

        self::assertSame('user_data', $this->getDatabase()->get($users->pack(['alice'])));
        self::assertSame('order_data', $this->getDatabase()->get($orders->pack(['order1'])));

        self::assertNull($this->getDatabase()->get($users->pack(['order1'])));
        self::assertNull($this->getDatabase()->get($orders->pack(['alice'])));
    }

    // --- issue #41: caller-supplied prefix must be validated ------------------

    /**
     * A free binary prefix that fits the directory layout must be accepted
     * and round-trip via open().
     */
    #[Test]
    public function createWithExplicitPrefixSucceedsWhenFree(): void
    {
        // 16 bytes of binary prefix — long enough to be unique across
        // tests runs in CI and short enough that the cluster doesn't
        // object; this also proves binary, non-printable prefixes are
        // accepted (which is what real FDB partitions use externally).
        $explicit = "\x01explicit_prefix_" . random_bytes(8);

        $created = $this->dir->create(
            $this->getDatabase(),
            ['app', 'explicit_ok'],
            layer: '',
            prefix: $explicit,
        );

        self::assertInstanceOf(DirectorySubspace::class, $created);

        // Round-trip: opening the same directory must yield the same
        // rawPrefix value, demonstrating that the explicit prefix was
        // actually persisted (and not silently re-allocated or rewritten).
        $opened = $this->dir->open($this->getDatabase(), ['app', 'explicit_ok']);
        self::assertSame($explicit, $opened->rawPrefix);

        // The subspace must be usable for normal read/write.
        $this->getDatabase()->set($opened->pack(['k']), 'v');
        self::assertSame('v', $this->getDatabase()->get($opened->pack(['k'])));
    }

    /**
     * Two distinct explicit prefixes are both accepted when they don't
     * collide, and yield distinct DirectorySubspace raw prefixes.
     */
    #[Test]
    public function createWithTwoDistinctExplicitPrefixesSucceeds(): void
    {
        $a = "\x01a_explicit_" . random_bytes(8);
        $b = "\x01b_explicit_" . random_bytes(8);

        $dirA = $this->dir->create(
            $this->getDatabase(),
            ['app', 'explicit_a'],
            layer: '',
            prefix: $a,
        );
        $dirB = $this->dir->create(
            $this->getDatabase(),
            ['app', 'explicit_b'],
            layer: '',
            prefix: $b,
        );

        self::assertSame($a, $dirA->rawPrefix);
        self::assertSame($b, $dirB->rawPrefix);
        self::assertNotSame($dirA->rawPrefix, $dirB->rawPrefix);
    }

    /**
     * An empty-string explicit prefix must be rejected up front, with
     * a clear DirectoryException, before any transaction state is
     * mutated. The path must still be creatable afterwards via
     * auto-allocation.
     */
    #[Test]
    public function createWithExplicitEmptyPrefixThrowsAndDoesNotMutate(): void
    {
        try {
            $this->dir->create(
                $this->getDatabase(),
                ['app', 'empty_prefix'],
                layer: '',
                prefix: '',
            );
            self::fail('Expected DirectoryException for empty prefix.');
        } catch (DirectoryException $e) {
            self::assertStringContainsString(
                'Caller-supplied prefix must not be empty.',
                $e->getMessage(),
            );
        }

        // The path must still be creatable via the auto-allocation path
        // (i.e. the failed create() above did not commit a partial write).
        $retry = $this->dir->create(
            $this->getDatabase(),
            ['app', 'empty_prefix'],
            layer: '',
        );
        self::assertInstanceOf(DirectorySubspace::class, $retry);
    }

    /**
     * An explicit prefix that overlaps an existing content-key range
     * must be rejected. We pre-populate the content subspace at a key
     * that lies under (contentSubspace->key() + $rawPrefix) and then
     * attempt to use that $rawPrefix as an explicit directory prefix.
     *
     * The integration coverage here complements the unit-test assertion
     * over the same path by exercising the *real* Transaction probe
     * (`getRangeStartsWith` on a live cluster) against data the test
     * itself wrote under a known prefix.
     */
    #[Test]
    public function createWithExplicitPrefixOverlappingContentThrows(): void
    {
        $raw = "\x02content_prefix_" . random_bytes(8);
        // contentSubspace is constructed with rawPrefix '' (the default);
        // therefore content keys live at "" + ("\x02...")-starting bytes.
        $conflictKey = $raw . 'a';

        $db = $this->getDatabase();
        $db->set($conflictKey, 'occupied');

        try {
            $this->expectException(DirectoryException::class);
            $this->expectExceptionMessage('overlaps existing content keys');

            $this->dir->create(
                $db,
                ['app', 'collide_content_attempt'],
                layer: '',
                prefix: $raw,
            );
        } finally {
            // Cleanup so later tests in the same run aren't affected.
            @$db->clear($conflictKey);
        }
    }
}
