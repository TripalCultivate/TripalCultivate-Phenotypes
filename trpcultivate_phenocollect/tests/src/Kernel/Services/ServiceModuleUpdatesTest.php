<?php

namespace Drupal\Tests\trpcultivate_phenocollect\Kernel\Services;

use Drupal\Core\Database\Connection;
use Drupal\Tests\tripal_chado\Kernel\ChadoTestKernelBase;
use Drupal\tripal_chado\Database\ChadoConnection;
use Drupal\tripal\Services\TripalLogger;
use Drupal\trpcultivate_phenocollect\Service\SetupModuleService;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests module updates for trpcultivate_phenocollect.
 *
 * @group trpcultivate_phenocollect
 */
#[Group('trpcultivate_phenocollect')]
#[RunTestsInSeparateProcesses]
class ServiceModuleUpdatesTest extends ChadoTestKernelBase {

  /**
   * Modules to enable.
   *
   * @var array
   */
  protected static $modules = [
    'field',
    'field_ui',
    'field_group',
    'path',
    'path_alias',
    'system',
    'user',
    'views',
    'tripal',
    'tripal_chado',
    'tripal_layout',
    'trpcultivate',
    'trpcultivate_phenotypes',
    'trpcultivate_phenocollect',
  ];

  /**
   * A Database query interface for querying Chado using Tripal DBX.
   *
   * @var \Drupal\tripal_chado\Database\ChadoConnection
   */
  protected ChadoConnection $chado_connection;

  /**
   * Drupal database connection.
   *
   * @var \Drupal\Core\Database\Connection
   */
  protected Connection $drupaldb_connection;

  /**
   * Phenotypes collect module setup service.
   *
   * @var \Drupal\trpcultivate_phenocollect\Service\SetupModuleService
   */
  protected SetupModuleService $service_ModuleSetup;

  /**
   * Tripal Logger log message.
   *
   * @var string|null
   */
  private string|null $log_message = NULL;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    // Set test environment.
    \Drupal::state()->set('is_a_test_environment', TRUE);

    // Set database connections.
    $this->chado_connection = $this->createTestSchema(ChadoTestKernelBase::PREPARE_TEST_CHADO);
    $this->drupaldb_connection = $this->container->get('database');

    // Mock Tripal Logger.
    $mock_logger = $this->getMockBuilder(TripalLogger::class)
      ->onlyMethods(['notice'])
      ->getMock();

    $mock_logger->method('notice')
      ->willReturnCallback(function ($message) {
        $this->log_message = $message;
        return NULL;
      }
    );

    $this->container->set('tripal.logger', $mock_logger);

    $this->service_ModuleSetup = $this->container->get('trpcultivate_phenocollect.setup_module_service');

    $this->container->get('module_handler')->loadInclude('trpcultivate_phenocollect', 'install');
  }

  /**
   * Test replicate Chado tables.
   */
  public function testCreateRawPhenotypesStorage() {

    // Call module setup service create storage method.
    $this->service_ModuleSetup->createRawPhenotypeStorage();

    $chado_schema = $this->chado_connection->schema();

    $base_table = 'phenotype';
    $prop_table = $base_table . 'prop';

    foreach ([$base_table, $prop_table] as $table) {
      // Chado version.
      $expected_columns = $this->chado_connection
        ->select('information_schema.columns', 'info')
        ->fields('info', ['column_name', 'data_type'])
        ->condition('info.table_name', $table, '=')
        ->execute()
        ->fetchAllKeyed();

      $this->assertNotEmpty(
        $expected_columns,
        'The Chado table ' . $table . ' does not contain any table columns.',
      );

      // Drupal version. Replicated in Drupal database schema.
      $this->assertTrue(
        $this->drupaldb_connection->schema()->tableExists($table, FALSE),
        'The Chado table ' . $table . ' is expected in Drupal DB',
      );

      $actual_columns = $this->drupaldb_connection
        ->select('information_schema.columns', 'info')
        ->fields('info', ['column_name', 'data_type'])
        ->condition('info.table_name', $table, '=')
        ->execute()
        ->fetchAllKeyed();

      $this->assertSame(
        $expected_columns,
        $actual_columns,
        'The Drupal table ' . $table . ' does not contain expected table columns.',
      );
    }

    // Check that existing phenotype storage do not have their tables recreated.
    $this->assertNull(
      $this->service_ModuleSetup->createRawPhenotypeStorage(),
      'Phenotypes collect module setup should return NULL if the raw phenotype storage tables are already setup.'
    );

    $this->assertNull(
      $this->log_message,
      'Phenotypes collect module setup should not log a notice for tables already created.'
    );
  }

  /**
   * Test phenotype tables do not exist.
   */
  public function testTablesDoNotExist() {

    $base_table = 'phenotype';
    $prop_table = $base_table . 'prop';
    $pheno_tables = [$base_table, $prop_table];

    $drupaldb_schema = $this->drupaldb_connection->schema();

    $drupaldb_schema_name = $this->drupaldb_connection
      ->query('SELECT current_schema()')
      ->fetchField();

    // Remove tables to start.
    foreach ($pheno_tables as $table) {
      $this->drupaldb_connection
        ->query("DROP TABLE IF EXISTS $drupaldb_schema_name.$table");

      $this->assertFalse(
        $drupaldb_schema->tableExists($table, FALSE),
        'The Chado table ' . $table . ' should not exist before replication.',
      );
    }

    // Rebuild the tables.
    $this->service_ModuleSetup->createRawPhenotypeStorage();

    foreach ($pheno_tables as $table) {
      $this->assertTrue(
        $drupaldb_schema->tableExists($table, FALSE),
        'The Chado ' . $table . ' table was not created.',
      );
    }

    $this->log_message = NULL;

    // Check that existing phenotype storage do not have their tables recreated
    // by the update hook.
    $this->assertNull(
      trpcultivate_phenocollect_update_10001(),
      'Phenotypes collect module setup should return NULL if the raw phenotype storage tables are already setup.'
    );

    $this->assertNull(
      $this->log_message,
      'Phenotypes collect module setup should not log a notice for tables already created.'
    );
  }

}
