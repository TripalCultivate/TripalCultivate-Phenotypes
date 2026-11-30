<?php

declare(strict_types=1);

namespace Drupal\trpcultivate_phenotypes\Service;

use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\tripal_chado\Database\ChadoConnection;
use Drupal\tripal\Services\TripalLogger;

/**
 * Provides CRUD operation for phenotype and phenotypeprop records.
 *
 * This service manaegs phenotype measurement data and associated passport data
 * in the Drupal and Chado database schemas.
 *
 * Definitions:
 * - raw - refers to unpublished phenotype data.
 * - analyzed - refers to sanitized and published phenotype data.
 */
class PhenotypesStorageService {

  /**
   * Database connection reference based on phenotype context.
   *
   * Phenotype Context - database connection:
   * - raw: public (Drupal database connection).
   * - analyzed: Chado database connection.
   *
   * @var \Drupal\Core\Database\Connection
   */
  private Connection $database_connection;

  /**
   * Phenotypes data type context.
   *
   * Operations on phenotypes will be restricted to data type context.
   *
   * @var string|null
   */
  protected string|null $phenotype_context = NULL;

  /**
   * Phenotypes metadata context.
   *
   * An associative array containing metadata used to identify and associate
   * the phenotypic data with its corresponding experiment. The following keys
   * are expected:
   * - project_id: the project_id of the project (experiment) associated with
   *   the phenotypic data.
   * - genus: the specific genus corresponding to the project_id.
   *
   * Other method may add additional context to this property.
   * - stock_id: the germplasm context used when inserting phenotype.
   *
   * @var array
   */
  protected array $metadata_context = [];

  /**
   * Passport data configuration name to configuration value (id) mapping.
   *
   * @var array
   */
  public readonly array $resolved_labels;

  /**
   * The table name that contains phenotypes.
   *
   * @var string
   */
  public const PHENOTYPES_TABLE = 'phenotype';

  /**
   * The table name that contains phenotypes property (passport data).
   *
   * @var string
   */
  public const PHENOTYPESPROP_TABLE = 'phenotypeprop';

  /**
   * Context key to alias mapping array.
   *
   * @var array
   */
  public const DATA_TYPE_MODULE_MAP = [
    'raw' => 'trpcultivate_phenocollect',
    'analyzed' => 'trpcultivate_phenoshare',
  ];

  /**
   * Passport data terms.
   *
   * This is a list of passport data configuration names that corresponds to the
   * first 7 columns in a data file.
   *
   * In a data file row, the passport data columns are indexed (0-based) 0 for
   * name, 1 for entry, 2 for block, 3 for Sample Type, 4 for replicate, 5 for
   * Timepoint, and 6 for treatment.
   *
   * - name (config name: germplasm_name) aka: Germplasm Name
   * - Entry (sample_entry) aka: Sample Name
   * - block (experiment_group) aka: Group
   * - Sample Type (experiment_container) aka: Experimental Unit
   * - replicate (replicate) aka: Replicate
   * - Timepoint (experiment_timepoint) aka: Timepoint
   * - treatment (experiment_treatment) aka: Treatment
   *
   * Exactly seven items make up the passport data columns. The order of the
   * items is critical and must be preserved exactly as specified.
   *
   * @var array
   */
  public const PASSPORT_DATA_CONFIG_NAMES = [
    0 => 'germplasm_name',
    1 => 'sample_entry',
    2 => 'experiment_group',
    3 => 'experiment_container',
    4 => 'experiment_replicate',
    5 => 'experiment_timepoint',
    6 => 'experiment_treatment',
  ];

  /**
   * An array of passport data configuration names that corresponding value
   * require conversion into database reference id (ie. Germplasm - Stock ID).
   *
   * @see Drupal\trpcultivate_phenotypes\Service\PhenotypeStorageService::resolvePassportDataValue().
   *
   * @var array
   */
  public const CONVERT_CONFIG_NAMES = [
    'germplasm_name',
  ];

  /**
   * Phenotypes Storage Service class constructor.
   *
   * @param \Drupal\Component\Uuid\UuidInterface $service_uuid
   *   Drupal UUID generator service.
   * @param \Drupal\Core\Database\Connection $drupaldb_connection
   *   Drupal database connection.
   * @param \Drupal\Core\Extension\ModuleHandlerInterface $module_handler
   *   Drupal module handler service.
   * @param \Drupal\tripal_chado\Database\ChadoConnection $chado_connection
   *   Chado database connection.
   * @param \Drupal\tripal\Services\TripalLogger $tripal_logger
   *   Tripal Logger service.
   * @param \Drupal\Core\Database\Connection $drupaldb_connection
   *   Drupal database connection.
   * @param \Drupal\tripal_chado\Database\ChadoConnection $chado_connection
   *   The connection to the Chado database.
   * @param \Drupal\tripal\Services\TripalLogger $tripal_logger
   *   Tripal logger service.
   */
  public function __construct(
    protected UuidInterface $service_uuid,
    protected Connection $drupaldb_connection,
    protected ModuleHandlerInterface $module_handler,
    protected ChadoConnection $chado_connection,
    protected TripalLogger $tripal_logger,
    protected ExperimentPhenoComboService $service_PhenoCombo,
    protected TripalCultivatePhenotypesGenusProjectService $service_GenusProject,
    protected TripalCultivatePhenotypesTermsService $service_Terms,
  ) {

  }

  /**
   * Set the phenotype context and associated database connection.
   *
   * This context is used to restrict all operations so that only
   * records belonging to the specified phenotype and metadata contexts can be
   * accessed, retrieved or modified. In addition, it determines which database
   * housing relevant phenotype relations to use.
   *
   * Phenotype Context - database connection:
   * - raw: public (Drupal database connection).
   * - analyzed: Chado database connection.
   *
   * @param $phenotype_context
   *   Either raw or analyzed, unpublished or published phenotype, respectively.
   * @param int $project_id
   *   The project_id of the project (experiment) source of phenotypic data.
   * @param string $genus
   *   The specific genus corresponding to the project_id.
   *
   * @throws \Exception
   *   - If corresponding module of a data type is not installed/enabled module.
   * @throws \InvalidArgumentException
   * - If Phenotype context key is not 'raw' nor 'analyzed'.
   * - If Project and Genus contexts are not configured for phenotypes.
   */
  public function setPhenotypeContext(string $phenotype_context, int|string $experiment, string $genus): void {

    $data_types = array_keys(self::DATA_TYPE_MODULE_MAP);
    if (!in_array($phenotype_context, $data_types, TRUE)) {
      throw new \InvalidArgumentException(
        sprintf(
          'Unsupported phenotype context: %s is not a supported context key. Use [%s].',
          $phenotype_context, implode(', ', $data_types)
        )
      );
    }

    $module_name = self::DATA_TYPE_MODULE_MAP[$phenotype_context];
    if (!$this->module_handler->moduleExists($module_name)) {
      throw new \Exception(
        sprintf(
          'Unable to configure phenotype context: %s is not installed or enabled module.
           Please install this module and try again.',
          $module_name
        )
      );
    }

    $project_id = ExperimentPhenoComboService::resolveExperimentToProjectId($experiment);
    $project_genus = $this->service_GenusProject->getGenusOfProject($project_id);

    if (empty($project_genus) || !in_array($genus, $project_genus, TRUE)) {
      throw new \InvalidArgumentException(
        'Invalid phenotype metadata context: Project and genus metadata are not configured for phenotypes.'
      );
    }

    $this->phenotype_context = $phenotype_context;
    $this->metadata_context = ['project_id' => $project_id, 'genus' => $genus];

    // Resolve the database connection for the selected context.
    $this->resolveDatabaseConnection();
  }

  /**
   * Resolve PhenoCombo labels.
   *
   * This sets the property 'resolved_labels' with an associative array keyed by
   * the index position (0-based) in the header row. The value is an associative
   * array keyed by the corresponding header label, with the value containing
   * the resolved trait-method-unit combo represented by attr_id, assay_id, and
   * unit_id database reference IDs.
   *
   * @param array $header_row
   *   An array containing phenotypic trait names (column headers). The first
   *   row in the data file (index 0).
   */
  public function resolveHeaderRowLabels(array $header_row): void {

    $this->ensurePhenotypeContextIsSet();

    $this->service_PhenoCombo->setExperiment($this->metadata_context['project_id']);
    // $this->service_PhenoCombo->setGenus($this->metadata_context['genus']);

    $resolved_labels = [];
    $passportdata_count = count(self::PASSPORT_DATA_CONFIG_NAMES);

    // All labels expressed in trait-method-unit combinations.
    $phenocombo_keys = array_values($this->service_PhenoCombo::PHENOCOMBO_FIELD_MAP);
    foreach ($header_row as $index => $label) {
      // Passport data labels.
      if ($index < $passportdata_count) {
        $config_name = self::PASSPORT_DATA_CONFIG_NAMES[$index];

        $resolved_labels[$index][$config_name] = array_combine(
          $phenocombo_keys,
          [$this->service_Terms->getTermId($config_name), '', '']
        );

        continue;
      }

      // PhenoCombo labels.
      $label = trim($label);
      $pheno_combo = $this->service_PhenoCombo->getExperimentPhenoCombo($label);

      if ($pheno_combo) {
        $resolved_labels[$index][$label] = array_combine(
          $phenocombo_keys,
          [$pheno_combo->attr_id, $pheno_combo->assay_id, $pheno_combo->unit_id]
        );
      }
    }

    $this->resolved_labels = $resolved_labels;
  }

  /**
   * Insert a single row of phenotypic data into the database.
   *
   * Data row contains values corresponding to the column headers (label)
   * previously resolved through resolveHeaderRowLabels(). The first seven label
   * items are passport data, while the remaining columns contain phenotype
   * measurement values.
   *
   * This method requires setPhenotypeContext() and resolveHeaderRowLabes() to
   * be called beforehand.
   *
   * @see Drupal\trpcultivate_phenotypes\Service\PhenotypeStorageService::setPhenotypeContext().
   * @see Drupal\trpcultivate_phenotypes\Service\PhenotypeStorageService::resolveHeaderRowLabels().
   *
   * It is recommended to execute this method within an active database
   * transaction to maintain data integrity and allow rollback if the insert
   * operation fails.
   *
   * @param array $data_row
   *   An indexed array containing the passport and measurement values for a
   *   single data row, excluding the header row (first row in the data file).
   */
  public function insertPhenotypeRow(array $data_row): void {

    if (empty($data_row)) {
      return;
    }

    $this->ensurePhenotypeContextIsSet();
    $this->ensureHeaderRowLabelsAreResolved();

    $config_names = self::PASSPORT_DATA_CONFIG_NAMES;
    $config_names_count = count($config_names);
    $cache_metadata_context = $this->metadata_context;

    foreach ($data_row as $index => $value) {
      // The first seven items in the data row pertain to passport data.
      // Resolve passport data that needs to be converted into database ID
      // reference number (ie. Germplasm Name - Stock ID).
      if ($index < $config_names_count) {
        $label = $config_names[$index];
        $value = $this->resolvePassportDataValue($label, $value);

        if (in_array($label, self::CONVERT_CONFIG_NAMES)) {
          $this->metadata_context[$label] = $value;
        }

        continue;
      }

      // The rest of the data points are phenotypic measurements.
      $label = array_key_first($this->resolved_labels[$index]);
      $measurement = $this->resolved_labels[$index][$label];
      $phenotype_id = $this->insertMeasurementData($measurement, $value);

      // Restore metadata context and free up any resolved values for next item.
      $this->metadata_context = $cache_metadata_context;

      // Create phenotype properties. Insert passport data items.
      $this->insertPassportData($phenotype_id, $data_row);
    }
  }

  /**
   * Insert a single measurement record into phenotype table.
   *
   * @param array $measurement
   *   The trait-method-unit combination corresponding to the phenotype table's
   *   attr_id, assay_id, and unit_id columns. This represents the resolved
   *   PhenoCombo label provided in the header row for each data entry.
   *   @see Drupal\trpcultivate_phenotypes\Service\PhenotypeStorageService::resolveHeaderRowLabels().
   *   @see Drupal\trpcultivate_phenotypes\Service\PhenotypeStorageService::insertPhenotypeRow().
   * @param int|string $value
   *   The value for the corresponding column header.
   *
   * @return int
   *   The phenotype_id generated from the insert measurement operation.
   */
  private function insertMeasurementData(array $measurement, int|string $value): int {

    // Ensure measurement is not empty.
    if (empty($measurement)) {
      throw new \InvalidArgumentException(
        'Failed to insert measurement: unrecognized PhenoCombo label used.'
      );
    }

    $phenotype_id = $this->database_connection->insert(self::PHENOTYPES_TABLE)
      ->fields(
        $measurement +
        [
          'stock_id' => $this->metadata_context['germplasm_name'],
          'project_id' => $this->metadata_context['project_id'],
          'uniquename' => $this->service_uuid->generate(),
          'value' => $value,
        ]
      )
      ->execute();

    return (int) $phenotype_id;
  }

  /**
   * Insert passport data into phenotypeprop table.
   *
   * @param int $phenotype_id
   *   The phenotype_id generated when inserting the measurement record.
   *   @see Drupal\trpcultivate_phenotypes\Service\PhenotypeStorageService::insertPhenotypeRow().
   * @param array $data_row
   *   An indexed array of phenotypic/measurement values representing a single
   *   row in the data file, excluding the first row (index 0, column headers).
   *   @see Drupal\trpcultivate_phenotypes\Service\PhenotypeStorageService::insertPhenotypeRow().
   */
  private function insertPassportData(int $phenotype_id, array $data_row): void {

    // Ensure there is phenotype_id when calling this method.
    if ($phenotype_id < 1) {
      throw new \InvalidArgumentException(
        sprintf(
          'Failed to create phenotype property: the phenotype_id is invalid or does not exist.
          Ensure that the corresponding measurement data has been inserted before calling %s.',
          get_class($this)
        )
      );
    }

    $insert_passportdata = $this->database_connection->insert(self::PHENOTYPESPROP_TABLE)
      ->fields(['phenotype_id', 'type_id', 'value']);

    // The first seven items of the data row correspond to passport data.
    foreach (self::PASSPORT_DATA_CONFIG_NAMES as $index => $config_name) {
      if (empty($data_row[$index])) {
        throw new \InvalidArgumentException(
          sprintf('Empty phenotype property value: could not save an empty passport data value.')
        );
      }

      $insert_passportdata->values([
        $phenotype_id,
        $this->resolved_labels[$index][$config_name]['attr_id'],
        $data_row[$index],
      ]);
    }

    $insert_passportdata->execute();
  }

  /**
   * Resolve which database connection to reference for a phenotype context.
   *
   * Phenotype Context - database connection:
   * - raw: public (Drupal database connection).
   * - analyzed: Chado database connection.
   */
  private function resolveDatabaseConnection(): void {

    switch ($this->phenotype_context) {

      case 'raw':
        $this->database_connection = $this->drupaldb_connection;
        break;

      case 'analyzed':
        $this->database_connection = $this->chado_connection;
        break;
    }
  }

  /**
   * Ensures that phenotype context has been set.
   */
  protected function ensurePhenotypeContextIsSet(): void {

    if ($this->phenotype_context === NULL) {
      throw new \Exception(
        sprintf(
          'Phenotype context not set error in %s: phenotype context must be set before performing operations.
           Use setPhenotypeContext(raw|analyzed) to set a phenotype context.',
          get_class($this)
        )
      );
    }
  }

  /**
   * Ensures that PhenoCombo labels have been resolved to individual
   * trait-method-unit cvterm id numbers.
   */
  protected function ensureHeaderRowLabelsAreResolved(): void {

    if (empty($this->resolved_labels)) {
      throw new \Exception(
        'Unresolved pheno combo labels. Run resolveHeaderRowLabels(HEADER ROW) before insering phenotypic data row.'
      );
    }
  }

  /**
   * Resolve value in passport data column into database reference id.
   *
   * @param string $config_name
   *   The configuration name of a passport data field.
   * @param int|string $value
   *   The corresponding value for a passport data column header in the
   *   data file.
   *
   * @return int|string
   *   The resolved database reference id number of the value or the same
   *   value if a configuration name has no defined resolver process.
   */
  protected function resolvePassportDataValue(string $config_name, int|string $value): int|string {

    $resolved_value = '';

    switch ($config_name) {

      case 'germplasm_name':

        // Resolve germplasm name to stock_id number.
        $resolved_value = $this->chado_connection->select('1:stock', 's')
          ->fields('s', ['stock_id'])
          ->condition('s.name', trim($value), '=')
          ->execute()
          ->fetchField();

        if ($resolved_value === FALSE) {
          throw new \Exception(
            sprintf(
              'Unrecognized passport data value value: the passport data value %s is
              invalid or does not exist in the database.',
              $config_name . ':' . $value
            )
          );
        }

        break;

      case 'sample_entry':
      case 'experiment_group':
      case 'experiment_container':
      case 'experiment_replicate':
      case 'experiment_timepoint':
      case 'experiment_treatment':

        $resolved_value = $value;

        break;
    }

    return $resolved_value;
  }

}
