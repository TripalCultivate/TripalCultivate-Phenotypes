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
 * This service manages phenotype measurement data and associated passport data
 * in the Drupal and Chado database schemas.
 *
 * NOTE: The importer is expected to perform thorough sanitation and validation
 * of all rows and columns in the data file before invoking this service. The
 * INSERT operation methods in this service intentionally perform only basic
 * validation, mainly checking values are not empty. Since data file processing
 * involves a significant volume of repetitive operation, these methods are
 * designed to minimize validation to improve processing efficiency and should
 * not relied upon as substitute for extensive validation.
 *
 * Definitions:
 * - raw - refers to unpublished phenotype data.
 * - analyzed - refers to sanitized and published phenotype data.
 */
class PhenotypesStorageService {

  /**
   * Database connection reference based on phenotype context.
   *
   * Phenotype context: database connection:
   * - raw: public (Drupal database connection).
   * - analyzed: chado (Chado database connection).
   *
   * @var \Drupal\Core\Database\Connection
   */
  private Connection $database_connection;

  /**
   * Phenotype context.
   *
   * Operations on phenotypes will be restricted to raw or analyzed phenotypes.
   *
   * @var string|null
   */
  protected string|null $phenotype_context = NULL;

  /**
   * Phenotype metadata context.
   *
   * An associative array containing metadata used to identify and associate
   * the phenotypic data with its corresponding experiment. The following keys
   * are expected:
   * - project_id: the project_id of the project (experiment) associated with
   *   the phenotypic data.
   * - stock_id: the germplasm ID used when inserting into phenotype table.
   *
   * @var array
   */
  protected array $metadata_context = [];

  /**
   * Stores column headers mapped to their corresponding term ID or trait combo.
   *
   * This property must be populated before the phenotype INSERT operation to
   * ensure that each column header can be correctly resolved to its term ID or
   * trait attr_id, assay_id, and unit_id combination.
   * @see Drupal\trpcultivate_phenotypes\Service\PhenotypeStorageService::resolveColumnHeaders()
   *
   * @var array
   */
  public readonly array $resolved_column_headers;

  /**
   * The table name that contains phenotypes.
   *
   * @var string
   */
  public const PHENOTYPE_TABLE = 'phenotype';

  /**
   * The table name that contains phenotype properties (passport data).
   *
   * @var string
   */
  public const PHENOTYPEPROP_TABLE = 'phenotypeprop';

  /**
   * Phenotype context to module mapping.
   *
   * @var array
   */
  public const DATA_TYPE_MODULE_MAP = [
    'raw' => 'trpcultivate_phenocollect',
    'analyzed' => 'trpcultivate_phenoshare',
  ];

  /**
   * Passport data configuration names.
   *
   * This is a list of passport data configuration names that corresponds to the
   * first seven columns in a data file.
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
   * @see Drupal\trpcultivate_phenotypes\config\trpcultivate_phenotypes.settings.yml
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
   * An array of passport data configuration names whose corresponding column
   * raw value require conversion into database reference ID number and maps to
   * a specific table column (ie. Germplasm Name - stock_id).
   * @see Drupal\trpcultivate_phenotypes\Service\PhenotypeStorageService::resolvePassportDataValue()
   *
   * @var array
   */
  public const PASSPORT_DATA_COLUMN_MAPPING = [
    'germplasm_name' => 'stock_id',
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
   * This context is used to restrict all operations so that only records
   * belonging to the specified phenotype and metadata contexts can be accessed,
   * retrieved or modified.
   *
   * Phenotype Context - database connection:
   * - raw: public (Drupal database connection).
   * - analyzed: Chado database connection.
   *
   * @param $phenotype_context
   *   Either raw or analyzed, unpublished or published phenotype, respectively.
   * @param \Drupal\tripal\Entity\TripalEntity|int|string $experiment
   *   The experiment identifier, either:
   *   - Experiment entity (Tripal Entity) the experiment entity object where
   *     the backend base table property is Chado 'project' table.
   *   - An integer (int) value corresponding to the project_id number.
   *   - A string (string) value corresponding to the project name.
   *   Both int and string forms reference a field from the same Chado
   *   'projects' table.
   *
   * @throws \Exception
   *   - If corresponding module of a data type is not installed/enabled module.
   * @throws \InvalidArgumentException
   *   - If Phenotype context key is not 'raw' nor 'analyzed'.
   *   - If Project and Genus contexts are not configured for phenotypes.
   */
  public function setPhenotypeContext(string $phenotype_context, TripalEntity|int|string $experiment): void {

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

    $data_types = array_keys(self::DATA_TYPE_MODULE_MAP);
    if (!in_array($phenotype_context, $data_types, TRUE)) {
      throw new \InvalidArgumentException(
        sprintf(
          'Unsupported phenotype context: %s is not a supported context key. Use [%s].',
          $phenotype_context, implode(', ', $data_types)
        )
      );
    }

    $project_id = ExperimentPhenoComboService::resolveExperimentToProjectId($experiment);

    // Set metadata and data type contexts.
    $this->metadata_context = ['project_id' => $project_id];
    $this->phenotype_context = $phenotype_context;

    // Resolve the database connection for the selected context.
    $this->resolveDatabaseConnection();
  }

  /**
   * Resolve column headers into their corresponding term id or trait combo.
   *
   * This method populates the 'resolved_column_headers' property with an
   * associative array structured as follows:
   *
   * - The top level key represents the target phenotype storage table where the
   *   resolved term will be referenced.
   * - Each value in an associative array is keyed by an index (0-based) number
   *   corresponding to the header's position in the header row.
   * - Each entry maps the column header to its resolved value:
   *   - Passport data headers: the corresponding term ID.
   *   - PhenoCombo labels: the corresponding trait-method-unit combo or the
   *     attr_id, assay_id, and unit_id combination.
   *
   * This mehod requires setPhenotypeContext() to be called beforehand. It must
   * be executed after the header row of the data file has been identified and
   * before any phenotype INSERT operation.
   * @see Drupal\trpcultivate_phenotypes\Service\PhenotypeStorageService::ensureColumnHeadersAreResolved()
   *
   * @param array $column_headers
   *   Array of individual column header (already split into elements) and keyed
   *   (0-based) by index number that corresponds to its position in the header
   *   row (the first row or line in the data file).
   * @param string genus
   *   The genus associated with the experiment context used to resolve each
   *   column header (as PhenoCombo label). If omitted, the default genus will
   *   be used.
   *
   * @throws \InvalidArgumentException
   *   - If header row provided is empty.
   *   - The genus is not recognized (if provided).
   */
  public function resolveColumnHeaders(array $column_headers, string|null $genus = NULL): void {

    $this->ensurePhenotypeContextIsSet();

    if (empty($column_headers)) {
      throw new \InvalidArgumentException(
        'Failed to resolve column headers: the column header array provided is empty.'
      );
    }

    $project_genus = $this->service_GenusProject
      ->getGenusOfProject($this->metadata_context['project_id']);

    // Use the single genus the experiment is configured with if genus is not
    // supplied and set PhenoCombo service required contexts.
    $genus_context = (is_null($genus) && count($project_genus) == 1)
      ? reset($project_genus) : $genus;

    if (!in_array($genus_context, $project_genus)) {
      throw new \InvalidArgumentException(
        sprintf(
          'Unsupported genus: %s genus provided is not configured for use with the experiment.',
          $genus_context
        )
      );
    }

    $this->service_PhenoCombo->setExperiment($this->metadata_context['project_id']);
    // @TODO: uncomment with dependent PRs gbug276 and G272.
    // $this->service_PhenoCombo->setGenus($genus_context);

    $passport_data_count = count(self::PASSPORT_DATA_CONFIG_NAMES);
    $passport_data_headers = [];
    $measurement_labels = [];

    foreach ($column_headers as $index => $column) {
      $column = trim($column);

      // Resolve passport data header to their configuration term id.
      if ($index < $passport_data_count) {
        $term = self::PASSPORT_DATA_CONFIG_NAMES[$index];
        $passport_data_headers[$index][$term] = $this->service_Terms->getTermId($term);

        continue;
      }

      // Resolve measurement labels to their PhenoCOmbo trait-method-unit combo.
      $pheno_combo = $this->service_PhenoCombo->getExperimentPhenoCombo($column);

      if ($pheno_combo) {
        $measurement_labels[$index][$column] = [
          'attr_id' => $pheno_combo->attr_id,
          'assay_id' => $pheno_combo->assay_id,
          'unit_id' => $pheno_combo->unit_id,
        ];
      }
    }

    $this->resolved_column_headers = [
      self::PHENOTYPE_TABLE => $measurement_labels,
      self::PHENOTYPEPROP_TABLE => $passport_data_headers,
    ];
  }

  /**
   * Resolve which database connection to reference for a phenotype context.
   *
   * Phenotype Context - database connection:
   * - raw: public (Drupal database connection).
   * - analyzed: chado (Chado database connection).
   *
   * @return \Drupal\Core\Database\Connection
   *   Database connection corresponding to the phenotype context set.
   */
  public function resolveDatabaseConnection(): Connection  {

    $this->ensurePhenotypeContextIsSet();

    switch ($this->phenotype_context) {

      case 'raw':
        $this->database_connection = $this->drupaldb_connection;
        break;

      case 'analyzed':
        $this->database_connection = $this->chado_connection;
        break;
    }

    return $this->database_connection;
  }

  /**
   * Insert a single row or line of phenotypic data.
   *
   * Data row contains values corresponding to the column headers previously
   * resolved through resolveColumnHeaders(). The first seven items are passport
   * data, while the remaining columns contain phenotype measurement values.
   *
   * This method requires setPhenotypeContext() and resolveColumnHeaders() to
   * be called beforehand.
   * @see Drupal\trpcultivate_phenotypes\Service\PhenotypeStorageService::setPhenotypeContext()
   * @see Drupal\trpcultivate_phenotypes\Service\PhenotypeStorageService::resolveColumnHeaders()
   *
   * It is recommended to execute this method within an active database
   * transaction to maintain data integrity and allow database rollback if the
   * insert operation fails.
   * @see Drupal\trpcultivate_phenotypes\Service\PhenotypeStorageService::resolveDatabaseConnection()
   *
   * @param array $data_row
   *   An indexed array containing the passport data and measurement values for
   *   a single data row, excluding the header row (first row in the data file).
   */
  public function insertPhenotypeRow(array $data_row): void {

    if (empty($data_row)) {
      return;
    }

    $this->ensurePhenotypeContextIsSet();
    $this->ensureColumnHeadersAreResolved();

    $config_names_count = count(self::PASSPORT_DATA_CONFIG_NAMES);
    // Each item inserted may add context. This creates a copy of the orignial
    // metadata context to allow each item to start with a base context.
    $cache_metadata_context = $this->metadata_context;

    foreach ($data_row as $index => $raw_value) {

      // First seven columns are passport data. Pass each value to passport data
      // value resolver to resolve to its corresponding database reference ID.
      if ($index < $config_names_count) {
        $config_name = self::PASSPORT_DATA_CONFIG_NAMES[$index];
        $value = $this->resolvePassportDataValue($config_name, $raw_value);

        if ($map_col = (self::PASSPORT_DATA_COLUMN_MAPPING[$config_name] ?? NULL)) {
          $this->metadata_context[$map_col] = $value;
        }

        continue;
      }

      // The rest of the data points are phenotypic measurements.
      $measurement = $this->resolved_column_headers[self::PHENOTYPE_TABLE][$index];
      $phenotype_id = $this->insertMeasurementData($measurement, $raw_value);

      // Restore metadata context and free up context added for next item.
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
   *   @see Drupal\trpcultivate_phenotypes\Service\PhenotypeStorageService::resolveColumnHeaders()
   *   @see Drupal\trpcultivate_phenotypes\Service\PhenotypeStorageService::insertPhenotypeRow()
   * @param int|string $value
   *   The value for the corresponding column header.
   *
   * @return int
   *   The phenotype_id generated from the insert measurement operation.
   *
   * @throws \InvalidArgumentException
   *   - If measurement provided is empty.
   */
  private function insertMeasurementData(array $measurement, int|string $value): int {

    $label = array_key_first($measurement);
    $trait_method_unit = $measurement[$label];

    if (empty($measurement)) {
      throw new \InvalidArgumentException(
        'Failed to insert measurement: the measurement provided is empty.'
      );
    }

    $phenotype_id = $this->database_connection->insert(self::PHENOTYPE_TABLE)
      ->fields(
        $trait_method_unit +
        $this->metadata_context +
        [
          'uniquename' => $this->service_uuid->generate(),
          'value' => $value,
        ]
      )
      ->execute();

    if (!$phenotype_id) {
      throw new \Exception(
        sprintf(
          'Failed to insert measurement: database error occured while inserting %s: %s.',
          $label, (string) $value
        )
      );
    }

    return (int) $phenotype_id;
  }

  /**
   * Insert passport data into phenotypeprop table.
   *
   * @param int $phenotype_id
   *   The phenotype_id generated after a successful insert of a measurement
   *   record in phenotype table.
   *   @see Drupal\trpcultivate_phenotypes\Service\PhenotypeStorageService::insertPhenotypeRow()
   * @param array $data_row
   *   An indexed array containing the passport data and measurement values for
   *   a single data row, excluding the header row (first row in the data file).
   *   @see Drupal\trpcultivate_phenotypes\Service\PhenotypeStorageService::insertPhenotypeRow()
   *
   * @throws \InvalidArgumentException
   *   - If data row provided is empty.
   */
  private function insertPassportData(int $phenotype_id, array $data_row): void {

    if (empty($data_row)) {
      throw new \InvalidArgumentException(
        'Unable to create phenotype property: data row provided is empty.'
      );
    }

    $insert_passportdata = $this->database_connection->insert(self::PHENOTYPEPROP_TABLE)
      ->fields(['type_id', 'value', 'phenotype_id']);

    // The first seven items of the data row correspond to passport data.
    foreach (self::PASSPORT_DATA_CONFIG_NAMES as $index => $config_name) {
      if (empty($data_row[$index])) {
        throw new \InvalidArgumentException(
          sprintf('Empty phenotype property value: could not save an empty passport data value.')
        );
      }

      $insert_passportdata->values([
        $this->resolved_column_headers[self::PHENOTYPEPROP_TABLE][$index][$config_name],
        $data_row[$index],
        $phenotype_id,
      ]);
    }

    $insert_passportdata->execute();
  }

  /**
   * Ensures that phenotype context has been set.
   * @see Drupal\trpcultivate_phenotypes\Service\PhenotypeStorageService::setPhenotypeContext()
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
   * Ensures that the column headers are resolved.
   * @see Drupal\trpcultivate_phenotypes\Service\PhenotypeStorageService::resolveColumnHeader()
   */
  protected function ensureColumnHeadersAreResolved(): void {

    if (empty($this->resolved_column_headers)) {
      throw new \Exception(
        'Unresolved column headers. Run resolveColumnHeaders(HEADER ROW) before insering phenotypic data row.'
      );
    }
  }

  /**
   * Resolve a value from a passport data column.
   *
   * Identify the configured passport data column by its column index, then
   * convert the column's raw value into the corresponding database reference ID
   * using a configuration name to determine which value resolver logic to use.
   *
   * The value resolver processes (db query) the raw column value and returns
   * the resolved database reference ID, which is used as final value.
   *
   * @param string $config_name
   *   The configuration name of a passport data column header.
   * @param int|string $value
   *   The corresponding raw value for a passport data column header.
   *
   * @return int|string
   *   The resolved database reference ID number of the raw value or the same
   *   value if a configuration name has not defined value resolver logic.
   *
   * @throws \Exception
   *   - If germplasm_name failed to resolve to a stock_id.
   */
  protected function resolvePassportDataValue(string $config_name, int|string $value): int|string {

    $resolved_value = '';

    switch ($config_name) {

      case 'germplasm_name':

        // Resolve germplasm name into its stock_id number.
        $resolved_value = $this->chado_connection->select('1:stock', 's')
          ->fields('s', ['stock_id'])
          ->condition('s.name', trim((string) $value), '=')
          ->execute()
          ->fetchField();

        if ($resolved_value === FALSE) {
          throw new \Exception(
            sprintf(
              'Unrecognized passport data value: the passport data value %s is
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
