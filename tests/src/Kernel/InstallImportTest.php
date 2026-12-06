<?php

namespace Drupal\Tests\cookieless_stats\Kernel;

use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the one-time import of core Statistics totals on install.
 */
#[Group('cookieless_stats')]
#[RunTestsInSeparateProcesses]
class InstallImportTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['node', 'user', 'system'];

  /**
   * Creates a legacy node_counter table with two rows.
   */
  protected function createLegacyTable(): void {
    $this->container->get('database')->schema()->createTable('node_counter', [
      'fields' => [
        'nid' => ['type' => 'int', 'unsigned' => TRUE, 'not null' => TRUE, 'default' => 0],
        'totalcount' => ['type' => 'int', 'size' => 'big', 'unsigned' => TRUE, 'not null' => TRUE, 'default' => 0],
        'daycount' => ['type' => 'int', 'unsigned' => TRUE, 'not null' => TRUE, 'default' => 0],
        'timestamp' => ['type' => 'int', 'unsigned' => TRUE, 'not null' => TRUE, 'default' => 0],
      ],
      'primary key' => ['nid'],
    ]);
    $insert = $this->container->get('database')->insert('node_counter')
      ->fields(['nid', 'totalcount', 'daycount', 'timestamp']);
    $insert->values([1, 40, 2, 1700000000]);
    $insert->values([2, 7, 0, 1700000500]);
    $insert->execute();
  }

  /**
   * Both legacy rows are imported when the module is installed.
   */
  public function testImportOnInstall(): void {
    $this->createLegacyTable();
    $this->container->get('module_installer')->install(['cookieless_stats']);
    $rows = $this->container->get('database')
      ->select('cookieless_stats_node', 'n')
      ->fields('n', ['nid', 'total_views', 'last_viewed'])
      ->orderBy('nid')
      ->execute()
      ->fetchAllAssoc('nid');
    $this->assertCount(2, $rows);
    $this->assertEquals(40, $rows[1]->total_views);
    $this->assertEquals(1700000000, $rows[1]->last_viewed);
    $this->assertEquals(7, $rows[2]->total_views);
    $this->assertEquals(1700000500, $rows[2]->last_viewed);
  }

  /**
   * Installing without a legacy table imports nothing and does not fail.
   */
  public function testNoLegacyTable(): void {
    $this->container->get('module_installer')->install(['cookieless_stats']);
    $count = $this->container->get('database')
      ->select('cookieless_stats_node')
      ->countQuery()
      ->execute()
      ->fetchField();
    $this->assertEquals(0, $count);
  }

}
