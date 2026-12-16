<?php

namespace Drupal\trpcultivate_phenotypes\Plugin\TripalImporter;

use Drupal\Core\Ajax\AjaxResponse;
use Drupal\Core\Ajax\OpenDialogCommand;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Messenger\Messenger;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Render\Renderer;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Url;
use Drupal\tripal\Services\TripalFileRetriever;
use Drupal\tripal\Services\TripalLogger;
use Drupal\tripal\TripalBackendPublish\PluginManager\TripalBackendPublishManager;
use Drupal\tripal\TripalImporter\Attribute\TripalImporter;
use Drupal\tripal_chado\Controller\ChadoProjectAutocompleteController;
use Drupal\tripal_chado\Database\ChadoConnection;
use Drupal\tripal_chado\TripalImporter\ChadoImporterBase;
use Drupal\trpcultivate\Service\TripalCultivateFileTemplateService;
use Drupal\trpcultivate\TripalCultivateValidator\TripalCultivateValidatorManager;
use Drupal\trpcultivate_phenotypes\Plugin\Validators\ProjectGenusMatch;
use Drupal\trpcultivate_phenotypes\Service\ExperimentPhenoComboService;
use Drupal\trpcultivate_phenotypes\Service\TripalCultivatePhenotypesGenusProjectService;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Tripal Cultivate Phenotypes Importer.
 *
 * This Tripal importer loads both publish and unpublished phenotypes into
 * phenotype table in the Chado and Drupal databases, representing analyzed
 * and raw phenotypic data, respectively.
 */
#[TripalImporter(
   id: 'trpcultivate-phenotypes-importer',
   label: new TranslatableMarkup('Tripal Cultivate: Phenotypes Importer'),
   description: new TranslatableMarkup('Loads published and unpublished phenotypic data into the system.'),
   file_types: ['tsv'],
   upload_description: new TranslatableMarkup('Please provide a data file.'),
   upload_title: new TranslatableMarkup('Phenotypic Data File*'),
   use_analysis: FALSE,
   require_analysis: FALSE,
   use_button: FALSE,
   submit_disabled: FALSE,
   button_text: new TranslatableMarkup('Import'),
   file_upload: TRUE,
   file_local: FALSE,
   file_remote: FALSE,
   file_required: FALSE,
   cardinality: 1,
   menu_path: '',
   callback: '',
   callback_path: '',
  )]
class TripalCultivatePhenotypesImporter extends ChadoImporterBase implements ContainerFactoryPluginInterface {

  use StringTranslationTrait;

  /**
   * The key to reference the validation result array in Drupal storage system.
   *
   * @var string
   */
  private const VALIDATION_RESULT = 'validation_result';

  /**
   * Class property to hold passport data column headers and experiment
   * PhenoCombos (as header).
   *
   * @var array
   */
  private array $headers = [];

  /**
   * Headers required by this importer.
   *
   * @var array
   *
   * The following keys are required:
   * - 'name': The column header name as it should appear in the input file.
   * - 'description': A user-friendly description of the header that will be
   *   displayed to the user through the form.
   * - 'type': one of "required" or "optional" to indicate whether the column
   *   needs to have values present or not.
   *
   * NOTE: Order MUST reflect the desired order of headers in the input file.
   *
   * @var array
   */
  public const PASSPORT_DATA_COLUMNS = [
    [
      'name' => 'Germplasm Name',
      'description' => 'The official name of the accession phenotyped. This accession name should be an exact match of an accession previously imported using a Germplasm Importer.',
      'type' => 'required',
    ],
    [
      'name' => 'Sample Name',
      'description' => 'A unique identifier or label of the plant material being measured. For example, the germplasm entry number or the seed packet label.',
      'type' => 'required',
    ],
    [
      'name' => 'Group',
      'description' => 'A simple descriptor of the environmental variables for this particular grouping of experimental subjects or germplasm. For example, site location, heated vs. room temperature, or assay.',
      'type' => 'required',
    ],
    [
      'name' => 'Experimental Unit',
      'description' => 'The identifier for the physical entity (e.g. plot, plant, protein extraction) that measurements are being taken on. For example, the plot identifier in a field experiment or the test tube label in a biochemical assay.',
      'type' => 'required',
    ],
    [
      'name' => 'Replicate',
      'description' => 'The number indicating the replicate of the sample.',
      'type' => 'required',
    ],
    [
      'name' => 'Timepoint',
      'description' => 'The most specific timepoint common to all measurements recorded on a single row in the file. For example, if the measurements are days to various growth stages then this might be the planting date. Alternatively, if the measurements are all relating to specific biochemical assay run or drone flyover then the assay date or drone flyover date would be used in order to keep the rows of the file unique.',
      'type' => 'required',
    ],
    [
      'name' => 'Treatment',
      'description' => 'Refers to specific condition or manipulation that is applied. For example, fertilizer, weeding pressure, nitrogen supplementation, or temperature.',
      'type' => 'required',
    ],
  ];

  /**
   * Phenotype importer route definitions.
   *
   * @var array
   */
  public const PHENOTYPE_IMPORTER_ROUTE = [
    'route' => 'tripal.data_loaders_tripalimporter',
    'plugin_id' => 'trpcultivate-phenotypes-importer',
  ];

  /**
   * Phenotypes importer metadata payload keys.
   *
   * The metadata payload collected by the launchpad and passed to the file
   * importer is expected to contain the following keys:
   * - 'project_id': the research experiment (project) project id number.
   * - 'genus': genus name.
   * - 'backup': whether to create a user backup (1 - yes, 0 - no).
   * - 'data_type': either raw or analyzed.
   *
   * @var array
   */
  public const REQUIRED_METADATA_KEYS = [
    'project_id',
    'genus',
    'backup',
    'data_type',
  ];

  /**
   * Phenotypes importer metadata payload.
   *
   * Metadata keys supported are defined by the constant REQUIRED_METADATA_KEYS.
   *
   * @var array
   */
  protected array $metadata_payload;

  /**
   * The name of the main form wrapper element.
   *
   * @var string
   */
  protected const MAIN_FORM_WRAPPER = 'main_wrapper';

  /**
   * The data template file url.
   *
   * @var string
   */
  protected string $data_file_url = '';

  /**
   * Access flag to indicate if importer is ready for a file upload.
   *
   * @var bool
   */
  protected bool $file_upload_access = TRUE;

  /**
   * Constructs the phenotypes importer.
   *
   * @param array $configuration
   *   A configuration array containing information about the plugin instance.
   * @param string $plugin_id
   *   The plugin_id for the plugin instance.
   * @param mixed $plugin_definition
   *   The plugin implementation definition.
   * @param \Drupal\tripal_chado\Database\ChadoConnection $chado_connection
   *   The connection to the Chado database.
   * @param \Drupal\Core\Messenger\Messenger $messenger
   *   The Drupal Messenger service.
   * @param \Drupal\tripal\Services\TripalLogger $tripal_logger
   *   Tripal Logger service.
   * @param \Drupal\tripal\Services\TripalFileRetriever $file_retriever
   *   Tripal File Retriever service.
   * @param \Drupal\tripal\TripalBackendPublish\PluginManager\TripalBackendPublishManager $publish_manager
   *   Tripal Backend Publish plugin manager.
   * @param \Symfony\Component\HttpFoundation\RequestStack $service_RequestStack
   *   Drupal Route Match service.
   * @param \Drupal\Core\Render\Renderer $service_Renderer
   *   The Drupal renderer service.
   * @param \Drupal\trpcultivate_phenotypes\Service\ExperimentPhenoComboService $service_PhenoCombo
   *   PhenoCombo service.
   * @param \Drupal\trpcultivate\Service\TripalCultivateFileTemplateService $service_FileTemplate
   *   The service used to generate the termplate file.
   * @param \Drupal\trpcultivate\TripalCultivateValidator\TripalCultivateValidatorManager $service_validatorPluginManager
   *   The TripalCultivate validator plugin manager.
   * @param \Drupal\trpcultivate_phenotypes\Service\TripalCultivatePhenotypesGenusProjectService $service_GenusProject
   *   The genus-project service.
   */
  public function __construct(
    array $configuration,
    string $plugin_id,
    mixed $plugin_definition,
    protected ChadoConnection $chado_connection,
    Messenger $messenger,
    TripalLogger $tripal_logger,
    TripalFileRetriever $file_retriever,
    TripalBackendPublishManager $publish_manager,
    protected AccountProxyInterface $service_UserAccount,
    protected RequestStack $service_RequestStack,
    protected Renderer $service_Renderer,
    protected ExperimentPhenoComboService $service_PhenoCombo,
    protected TripalCultivateFileTemplateService $service_FileTemplate,
    protected TripalCultivateValidatorManager $service_validatorPluginManager,
    protected TripalCultivatePhenotypesGenusProjectService $service_GenusProject,
  ) {

    parent::__construct(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $chado_connection,
      $messenger,
      $tripal_logger,
      $file_retriever,
      $publish_manager,
    );

    $this->headers = self::PASSPORT_DATA_COLUMNS;
  }

  /**
   * {@inheritDoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {

    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('tripal_chado.database'),
      $container->get('messenger'),
      $container->get('tripal.logger'),
      $container->get('tripal.fileretriever'),
      $container->get('tripal.backend_publish'),
      $container->get('current_user'),
      $container->get('request_stack'),
      $container->get('renderer'),
      $container->get('trpcultivate_phenotypes.pheno_combo'),
      $container->get('trpcultivate.template_generator'),
      $container->get('plugin.manager.trpcultivate_validator'),
      $container->get('trpcultivate_phenotypes.genus_project'),
    );
  }

  /**
   * Configure all the validators this importer uses.
   *
   * @param array $form_values
   *   An array of the importer form values provided to formValidate.
   * @param string $file_mime_type
   *   A string of the MIME type of the input file, usually grabbed from the
   *   file object using $file->getMimeType()
   *
   * @return array
   *   A listing of configured validator objects first keyed by their inputType.
   *   More specifically:
   *   - [inputType]: and array of validator instances. Not an
   *     associative array although the keys do indicate what
   *     order they should be run in.
   */
  public function configureValidators(array $form_values, string $file_mime_type) {

    $validators = [];
    return $validators;
  }

  /**
   * Configures and processes validation messages for the user.
   *
   * @param array $failures
   *   An array containing the return values from any failed validators. If
   *   validation was run for a validator instance, this is keyed by the unique
   *   name assigned to each validator-input type combination. This key will
   *   only contain values IF validation failed at any point that it was run. It
   *   is further keyed by row number IF the validator failed on that row as a
   *   row-level validator.
   *   Specifically:
   *   - [VALIDATOR INSTANCE NAME]
   *     - [ROW NUMBER (only if row-level validator)]
   *       - 'case': a developer-focused string describing the case checked.
   *       - 'valid': FALSE to indicate that validation failed.
   *       - 'failedItems': an array of items that failed. Structure of this
   *         array is dependent on the validator.
   *
   * @return array
   *   An array of feedback to provide to the user. It summarizes the validation
   *   results reported by the validators in formValidate (i.e. $failures). This
   *   array is keyed by a validation line, which is a string that is associated
   *   with a line in the validate UI dispalyed to the user. Specifically:
   *   - [VALIDATION LINE]:
   *     - 'title': A user-focused message describing the validation that took
   *       place.
   *     - 'status': One of: 'todo', 'pass', 'fail'.
   *     - 'details': A render array that will display details of any failures
   *       to guide the user to fix problems with their input file. The type of
   *       render array depends on the validator, but the most common types are
   *       item list and table.
   */
  public function processValidationMessages($failures) {

    $messages = [];
    return $messages;
  }

  /**
   * {@inheritDoc}
   *
   * Data file import workflow:
   * On intital page load, the importer checks for the presence of a metadata
   * payload. If none is found, the launchpad interface is displayed to allow
   * user enter the required metadata (research experiment, genus, and etc.).
   *
   * Before proceeding to file upload, a rediness check modal window prompts the
   * user to review and verify the column header requirements. The Continue
   * button submits the metdata provided.
   *
   * Once the importer detects the metadata payload, it grants acces to the file
   * upload component, allowing user to proceed with the uploading of data file.
   */
  public function form($form, &$form_state) {

    $form = parent::form($form, $form_state);

    // AJAX library dependencies.
    $form['#attached']['library'] = [
      'core/drupal.ajax',
      'core/drupal.dialog',
      'core/drupal.dialog.ajax',
      'trpcultivate/describe-header-window',
      'trpcultivate_phenotypes/importer-launchpad',
    ];

    // The main wrapper element that holds all active field elements and
    // launchpad panels used for AJAX references. The Help link and the headers
    // recheck link are included as content within this container.
    $main_wrapper = self::MAIN_FORM_WRAPPER;
    $form[$main_wrapper] = [
      '#type' => 'container',
      '#attributes' => ['id' => 'tcp-' . $main_wrapper],
      '#weight' => -99,
    ];

    // Common components.
    $quicklinks_wrapper = 'quick_links';
    $button_small_primary = ['button', 'button--small', 'button--primary'];
    $fa_help = '<i class="fa-regular fa-circle-question" title="%s"></i>';

    // @TODO: update the #url attribute to point to KP knowledgebase.
    $form[$main_wrapper][$quicklinks_wrapper] = [
      '#type' => 'container',
      '#attributes' => ['id' => 'tcp-quick-links'],
      'content' => [
        'help' => [
          'link' => [
            '#type' => 'link',
            '#url' => Url::fromRoute('<current>'),
            '#title' => [
              '#markup' => 'Need Help' . '<i class="fa-solid fa-circle-question fa-lg"></i>',
            ],
          ],
        ],
        'file_requirements' => [],
      ],
    ];

    // Validation result window.
    $storage = $form_state->getStorage();
    $validation_result = $storage[self::VALIDATION_RESULT] ?? '';

    if ($validation_result) {
      $form[$main_wrapper][self::VALIDATION_RESULT] = [
        '#type' => 'inline_template',
        '#theme' => 'validation_result_window',
        '#data' => ['validation_result' => $validation_result],
        '#weight' => -100,
      ];
    }

    // Fetch the query string (metadata payload) from the url.
    $request = $this->service_RequestStack->getCurrentRequest();
    $payload = $request->query->get('payload', NULL);

    // LAUNCHPAD:
    // The importer has no metadata payload - build the importer launchpad.
    if (is_null($payload) || empty($payload)) {
      $this->file_upload_access = FALSE;

      // Build metadata payload as input value becomes available.
      $this->metadata_payload = [];

      // Container for metadata fields, including Research Experiment and Genus.
      $metadata_field_container = 'metadata_field_container';
      $form[$main_wrapper][$metadata_field_container] = [
        '#type' => 'container',
        '#attributes' => ['class' => ['tcp-' . $metadata_field_container]],
      ];

      // Research Experiment: An autocomplete field. The value entered filters
      // the Genus field to show only genus configured for that experiment.
      $project = 'project';
      $project_val = $form_state->getValue($project, '');

      $form[$main_wrapper][$metadata_field_container][$project] = [
        '#type' => 'textfield',
        '#name' => $project,
        '#required' => TRUE,
        '#maxlength' => 255,
        '#default_value' => $project_val,
        '#title' => 'Research Experiment and Genus ' .
          sprintf(
            $fa_help,
            'Enter the name of the research experiment your data was generated as part of then select the genus for the germplasm represented within the data being uploaded. This genus must be configured for the selected Research Experiment. Please contact the site administrator if you do not see the intended genus.'
          ),
        '#attributes' => [
          'placeholder' => 'Research Experiment e.g., AGILE: Application of Genomic Innovation in the Lentil Economy',
          'autofocus' => 'autofocus',
          'onClick' => 'this.select()',
          'id' => 'tcp-field-project',
        ],
        '#autocomplete_route_name' => 'tripal_chado.generic_autocomplete',
        '#autocomplete_route_parameters' => [
          'base_table' => $project,
          'property_table' => $project . 'prop',
          'column_name' => 'name',
          'type_column' => 'x',
          'match_limit' => 5,
          'type_id' => 0,
        ],
        '#ajax' => [
          'callback' => [$this, 'populateGenusField'],
          'wrapper' => 'tcp-' . $main_wrapper,
          'event' => 'autocompleteclose change',
          'disable-refocus' => TRUE,
          'speed' => 'slow',
          'effect' => 'none',
          'progress' => [],
        ],
      ];

      // Genus: A select field. Changing to a genus will trigger the experiment-
      // specific data file template and pre-launch check panels to update.
      $genus = 'genus';

      $genus_options = $this->loadDefaultGenusOptions();
      if (empty($genus_options)) {
        throw new \Exception('No organism: the site has no organism.');
      }

      $project_id = ChadoProjectAutocompleteController::getPkeyId($project_val) ?? 0;
      $this->metadata_payload['project_id'] = $project_id;

      if ($project_val && $project_id) {
        $project_genus = $this->service_GenusProject->getGenusOfProject($project_id);
        $genus_options = empty($project) ? [] : array_combine($project_genus, $project_genus);
      }

      // Field wrapper for genus select element used to position the genus
      // inline with the research experiment autocomplete field.
      $genus_wrapper = $genus . '_wrapper';
      $form[$main_wrapper][$metadata_field_container][$genus_wrapper] = [
        '#type' => 'container',
        '#attributes' => ['class' => ['tcp-inline-element']],
      ];

      $genus_val = $form_state->getValue($genus, 0);
      $this->metadata_payload[$genus] = $genus_val;

      $form[$main_wrapper][$metadata_field_container][$genus_wrapper][$genus] = [
        '#type' => 'select',
        '#name' => $genus,
        '#title' => ucfirst($genus),
        '#title_display' => 'invisible',
        '#options' => $genus_options,
        '#empty_option' => 'Select a ' . ucfirst($genus),
        '#default_value' => $genus_val,
        '#element_validate' => [[$this, 'projectGenusValidate']],
        '#states' => [
          'disabled' => [
            ':input[name="' . $project . '"]' => ['value' => ''],
          ],
        ],
        '#ajax' => [
          'callback' => [$this, 'buildImporterLaunchpadPanels'],
          'wrapper' => 'tcp-' . $main_wrapper,
          'event' => 'change',
          'disable-refocus' => TRUE,
          'speed' => 'slow',
          'effect' => 'none',
          'progress' => [],
        ],
      ];

      // Panels:
      // The following form elements are HTML <details> panels that display
      // experiment-specific data file template and metadata input summary with
      // launchpad fields and button. The data file template panel is displayed
      // before the launchpad panel.
      $template_details = 'template_details';
      $form[$main_wrapper][$template_details] = [
        '#type' => 'details',
        '#title' => 'Data Collection Template File',
        '#attributes' => ['id' => 'tcp-' . $template_details],
        '#open' => FALSE,
        'content' => [
          '#markup' => 'Please enter a Research Experiment and select its corresponding Genus to view column headers and download a template file.',
        ],
      ];

      $launchpad_details = 'launchpad_details';
      $form[$main_wrapper][$launchpad_details] = [
        '#type' => 'details',
        '#title' => 'Upload Phenotypes',
        '#attributes' => ['id' => ['tcp-' . $launchpad_details]],
        '#open' => TRUE,
        'content' => [
          '#markup' => 'Please enter a Research Experiment and select its corresponding Genus to proceed.',
        ],
      ];

      // Panel contents:
      // Build the contents of the panels when project and genus have been
      // verified and that the pairing returned genus.
      $upload_metadata_met = ($project_val && $genus_val && $genus_options) ? TRUE : FALSE;

      // Update the headers property to include experiment-specific traits.
      if ($upload_metadata_met) {
        $this->service_PhenoCombo->setExperiment($project_id);
        $exp_pheno_combos = $this->service_PhenoCombo
          ->getAllExperimentPhenoCombos($genus_val, ['format' => 'header']);

        if ($exp_pheno_combos) {
          $this->headers = array_merge($this->headers, $exp_pheno_combos);
        }
      }

      $storage = $form_state->getStorage();
      $validation_result = $storage[self::VALIDATION_RESULT]['project_genus_match'] ?? '';

      if ($upload_metadata_met === TRUE && empty($validation_result)) {
        // The column header window contains a button to download a template
        // placed in the footer section of the window. Add a secondary button
        // in the title bar for quick access, regardless where the user is
        // viewing on the page.
        $form[$main_wrapper][$template_details]['content'] = [
          '#markup' => $this->describeUploadFileFormat(),
          'quick_download_template' => [
            '#type' => 'link',
            '#title' => 'Download a template file',
            '#url' => URL::fromUri('base:' . $this->data_file_url),
            '#attributes' => [
              'class' => $button_small_primary,
              'target' => '_blank',
            ],
          ],
        ];

        // Metadata input summary.
        $form[$main_wrapper][$launchpad_details]['content'] = $this->buildMetadataInputSummary($this->metadata_payload);

        // Launchpad fields and button.
        $controls_wrapper = 'controls_wrapper';
        $form[$main_wrapper][$launchpad_details][$controls_wrapper] = [
          '#type' => 'container',
          '#attributes' => [
            'class' => ['container-inline'],
            'id' => 'tcp-' . $controls_wrapper,
          ],
        ];

        // Fields in launchpad details are dynamically added.
        $user_input = $form_state->getUserInput();

        $controls_left = 'controls_align_left';
        $form[$main_wrapper][$launchpad_details][$controls_wrapper][$controls_left] = [
          '#type' => 'container',
          '#attributes' => ['class' => ['container-inline']],
          'content' => [
            '#markup' => 'Create a backup for user after upload '
              . sprintf($fa_help, 'Create a backup of the data file provided in the user account specified below once the upload is complete.')
              . '<br />'
          ],
        ];

        // The backup field (checkbox).
        $backup_val = $user_input['backup'] ?? 0;

        // The genus AJAX callback will set the default value of backup field to
        // 1 - create a backup.
        $trigger_el = $form_state->getTriggeringElement()['#name'] ?? '';
        $backup_val = ($trigger_el == 'genus') ? 1 : $backup_val;
        $this->metadata_payload['backup'] = $backup_val;

        $form[$main_wrapper][$launchpad_details][$controls_wrapper][$controls_left]['backup'] = [
          '#type' => 'checkbox',
          '#title' => '<i class="fa-regular fa-user"></i>' . $this->service_UserAccount->getAccountName(),
          '#title_display' => 'after',
          '#default_value' => $backup_val,
          '#limit_validation_errors' => [],
          '#attributes' => [
            'onclick' => 'if (!this.checked && !confirm(\'Are you sure you want to uncheck this?\')) { this.checked = true; }',
          ],
          '#ajax' => [
            'callback' => [$this, 'captureMetadataInput'],
            'event' => 'change',
            'wrapper' => 'tcp-' . $controls_wrapper,
            'progress' => [],
          ],
        ];

        $controls_right = 'controls_align_right';
        $form[$main_wrapper][$launchpad_details][$controls_wrapper][$controls_right] = [
          '#type' => 'container',
          '#attributes' => ['class' => ['container-inline']],
          'content' => [
            '#markup' => 'Data type '
              . sprintf($fa_help, 'Select the phenotype data type you are uploading. Choose Published if the data has been processed and sanitized for publication; otherwise, choose Unpublished.')
              . '<br />',
          ],
        ];

        // The data type field (radios as segmented button).
        // @TODO: using phenotype CRUD service data type - module mapping array,
        // check the module corresponding to a data type and create options only
        // if the module for the data type is enabled.
        $data_type_val = $user_input['data_type'] ?? 'raw';
        $this->metadata_payload['data_type'] = $data_type_val;

        $form[$main_wrapper][$launchpad_details][$controls_wrapper][$controls_right]['data_type'] = [
          '#type' => 'radios',
          '#title' => NULL,
          '#title_display' => 'invisible',
          '#description' => NULL,
          '#default_value' => $data_type_val,
          '#limit_validation_errors' => [],
          '#options' => [
            'raw' => 'Unpublished',
            'analyzed' => 'Published',
          ],
          '#ajax' => [
            'callback' => [$this, 'captureMetadataInput'],
            'event' => 'change',
            'wrapper' => 'tcp-' . $controls_wrapper,
            'progress' => [],
          ],
          '#theme_wrappers' => [],
          '#prefix' => '<div id="tcp-segmented-button-wrapper"><div id="tcp-data_type_segments">',
          '#suffix' => '</div></div>',
        ];

        // The button to proceed to pre-upload check window (link as button).
        $form[$main_wrapper][$launchpad_details][$controls_wrapper][$controls_right]['launch_modal'] = [
          '#type' => 'button',
          '#value' => 'Upload Phenotypes',
          '#attributes' => ['class' => $button_small_primary],
          '#client' => 'launchpad',
          '#ajax' => [
            'callback' => [$this, 'launchModalWindow'],
            'event' => 'click',
            'progress' => [],
          ],
        ];
      }
    }

    // FILE UPLOAD:
    // The importer has metadata input payload - prepare file upload interface.
    if ($this->file_upload_access === TRUE) {
      $metadata = self::decodeMetadataPayload($payload);
      $this->metadata_payload = $metadata;

      $project_name = ChadoProjectAutocompleteController::getProjectName((int) $metadata['project_id']) ?? '';
      if (empty($project_name)) {
        throw new \Exception('Unrecognized research experiment provided.');
      }

      // @TODO: use phenotype CRUD service to verify the data type context.
      if ($metadata['data_type'] != 'raw' && $metadata['data_type'] != 'analyzed') {
        throw new \Exception('Unsupported phenotype data type provided.');
      }

      $form[$main_wrapper][$quicklinks_wrapper]['content']['file_requirements']['button'] = [
        '#type' => 'button',
        '#value' => 'What should my file include?',
        '#attributes' => ['class' => ['button--small']],
        '#prefix' => '&nbsp;&nbsp;&nbsp;&nbsp;',
        '#client' => 'file_upload',
        '#ajax' => [
          'callback' => [$this, 'launchModalWindow'],
          'event' => 'click',
          'progress' => [],
        ],
      ];

      // Build metadata summary without option to change values.
      $form[$main_wrapper]['metadata_summary'] = [
        '#type' => 'container',
        '#attributes' => ['class' => 'tcp-metadata_field_container'],
        'content' => $this->buildMetadataInputSummary($metadata),
      ];
    }

    $form['file']['#access'] = $this->file_upload_access;
    $form['advanced']['#access'] = $this->file_upload_access;

    // This importer does not support using file sources from existing field.
    // #access: (bool) Whether the element is accessible or not; when FALSE,
    // the element is not rendered and the user submitted value is not taken
    // into consideration.
    $form['file']['file_upload_existing']['#access'] = FALSE;

    return $form;
  }

  /**
   * {@inheritDoc}
   */
  public function run() {}

  /**
   * {@inheritdoc}
   */
  public function postRun() {}

  /**
   * {@inheritdoc}
   */
  public function formSubmit($form, &$form_state) {
  }

  /**
   * {@inheritdoc}
   */
  public function formValidate($form, &$form_state) {
  }

  /**
   * From API callback: validate project and genus fields.
   *
   * Verify that only research experiment with configured genus can proceed to
   * upload phenotypes.
   */
  public function projectGenusValidate(array &$element, FormStateInterface $form_state, array &$form) {

    $triggering_element = $form_state->getTriggeringElement() ?? '';

    if ($triggering_element && $triggering_element['#name'] == 'genus') {
      $validator = 'project_genus_match';
      $failures = [];

      $form_state_values = $form_state->getValues();

      // Ignore validation if genus is not set. This could be selecting the
      // default option (Select a Genus).
      if (empty($form_state_values['genus'])) {
        return;
      }

      $form_state_values['project'] = $this
        ->stripPkeyIdFromAutocompleteValue($form_state_values['project']);

      $failures[$validator] = $this->service_validatorPluginManager
        ->createInstance($validator)
        ->validateMetadata($form_state_values);

      if ($failures[$validator]['valid'] === FALSE) {
        $storage = $form_state->getStorage();

        $storage[self::VALIDATION_RESULT] = [
          $validator => [
            'title' => 'Research Experiment exists and has been configured with selected genus',
            'status' => 'fail',
            'details' => ProjectGenusMatch::processItemWithSimpleList(
              $failures[$validator], ['project' => 'Research Experiment']
            ),
          ],
        ];

        $form_state->setStorage($storage);
      }
    }
  }

  /**
   * AJAX callback: update and referesh launchpad to populate genus field.
   */
  public function populateGenusField(array &$form, FormStateInterface $form_state) {

    return $form[self::MAIN_FORM_WRAPPER];
  }

  /**
   * AJAX callback: update and referesh launchpad to build launchpad panels.
   */
  public function buildImporterLaunchpadPanels(array &$form, FormStateInterface &$form_state) {

    return $form[self::MAIN_FORM_WRAPPER];
  }

  /**
   * AJAX callback: capture metadata input.
   */
  public function captureMetadataInput(array &$form, FormStateInterface $form_state) {

    return $form[self::MAIN_FORM_WRAPPER]['launchpad_details']['controls_wrapper'];
  }

  /**
   * AJAX callback: launch modal window.
   */
  public function launchModalWindow(array &$form, FormStateInterface $form_state) {

    $response = new AjaxResponse();

    // Modal window options.
    $selector = '#tcp-modal-window';
    $window_title = 'Phenotypes Importer';
    $options = ['modal' => TRUE, 'height' => 620, 'width' => 620];

    $metadata = $this->metadata_payload;

    // @TODO: reference the phenotype service mapping property.
    $data_type_mapping = ['raw' => 'unpublished', 'analyzed' => 'published'];

    // Assemble the column headers where the passport data headers are the first
    // seven items followed by PhenoCombo labels.
    $this->service_PhenoCombo->setExperiment($metadata['project_id']);
    $experiment_phenocombos = $this->service_PhenoCombo
      ->getAllExperimentPhenoCombos($metadata['genus'], ['format' => 'header']) ?? [];

    $column_headers = array_merge(
      TripalCultivatePhenotypesImporter::PASSPORT_DATA_COLUMNS,
      $experiment_phenocombos
    );

    // The source of the request.
    $client = $form_state->getTriggeringElement()['#client'];

    // Modal window setup: a brief friendly reminder, a title with the continue
    // button, and the list of column headers for review.
    $button_note = ($client == 'launchpad')
      ? 'Scroll up/down to review the column headers and activate the Continue button.'
      : 'Click [X] button to close the window.';

    $content = [];

    // Header section of the modal window containing the reminder, column count
    // and the continue button.
    $modalwin_header_wrapper = 'modalwin_header_wrapper';
    $content[$modalwin_header_wrapper] = [
      '#type' => 'container',
      '#attributes' => ['id' => 'tcp-' . $modalwin_header_wrapper],
      'content' => [
        'messages' => [
          '#theme' => 'status_messages',
          '#message_list' => [
            'status' => [
              $this->t(
                'Please verify that your <u>@data_type</u> phenotype data file meets the column header requirements. @button_note',
                [
                  '@data_type' => ucfirst($data_type_mapping[$metadata['data_type']]),
                  '@button_note' => $button_note,
                ]
              )
            ],
          ],
          '#status_headings' => [
            'status' => 'Pre-upload Check',
          ],
        ]
      ],
    ];

    // This button link is disabled on load but will activate upon scroll event,
    // inaccessible in the file upload page.
    $importer_route = TripalCultivatePhenotypesImporter::PHENOTYPE_IMPORTER_ROUTE;
    $content[$modalwin_header_wrapper]['header_requirements'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['container-inline']],
      'content' => [
        'count_wrapper' => [
          '#type' => 'container',
          'content' => [
            '#markup' => '<h4><i class="fa-solid fa-table-columns"></i>' . count($column_headers) . ' Column Headers</h4>',
          ],
        ],
        'button_link' => [
          '#type' => 'link',
          '#access' => ($client === 'launchpad') ? TRUE : FALSE,
          '#title' => [
            '#markup' => 'Continue to File Upload <i class="fa-solid fa-arrow-up-right-from-square"></i>',
          ],
          '#url' => Url::fromRoute(
            $importer_route['route'],
            ['plugin_id' => $importer_route['plugin_id']],
            ['query' => ['payload' => $this->encodeMetadataPayload($this->metadata_payload)]],
          ),
          '#attributes' => [
            'target' => '_blank',
            'class' => ['button', 'button--small', 'button--primary', 'tcp-button-disabled'],
            'id' => 'tcp-upload-ready-button',
          ],
        ],
      ],
    ];

    // The window content. A reminder that that first seven columns are passport
    // data column headers and must be in the order as shown. Show as 1st - 7th.
    $ordinals = ['st', 'nd', 'rd', 'th', 'th', 'th', 'th'];

    $rows = [];
    foreach ($column_headers as $i => $column_header) {
      // Each row is comprises of the ordinal/index, required/optional
      // pill-shaped header type, the column header, and a check mark.
      $rows[$i] = [
        [
          'data' => [
            '#markup' => $ordinals[$i] ? ($i + 1) . '<sup>' . $ordinals[$i] . '</sup>' : '-',
          ],
        ],
        [
          'data' => [
            '#markup' => '<span class="views-field">
              <small class="marker">' . $column_header['type'] . '</small></span> ' . $column_header['name'],
          ],
        ],
        ['data' => ['#markup' => '<i class="fa-solid fa-check"></i>']],
      ];
    }

    $content['preupload_content'] = [
      '#type' => 'container',
      'content' => [
        'headers_summary_table' => [
          '#type' => 'table',
          '#header' => [],
          '#rows' => $rows,
          '#attributes' => ['class' => ['tcp-summary-table']],
          '#allowed_tags' => ['i', 'span', 'small'],
        ],
        'content_footer' => [
          '#type' => 'container',
          '#attributes' => ['id' => 'tcp-modalwin-footer'],
        ],
      ],
    ];

    return $response->addCommand(new OpenDialogCommand($selector, $window_title, $content, $options));
  }

  /**
   * Describe the upload format including column descriptions + template file.
   *
   * Class TripalImporterBase is the parent class of this method and additional
   * documentation is available in reference link below.
   *
   * NOTE: This method supports full HTML markup output.
   *
   * All relevant information relating to expected column headers and usage
   * notes are laid out using the theme 'importer_header'. This is rendered
   * using the referenced TWIG file below.
   *
   * A template geneartor service is utilized to provide a downloadable file
   * template, pre-configured to contain all headers required. The link to
   * this template file is also formatted using the theme 'importer_header'.
   *
   * @return string
   *   The fully rendered HTML string produced by the 'importer_header' theme
   *   with the pertinent variables supplied by this method.
   *
   * @see Drupal\tripal\TripalImporter\TripalImporterBase::describeUploadFileFormat()
   * @see TripalCultivate\templates\describe-header-window.html.twig
   */
  public function describeUploadFileFormat() {

    // No need to display column headers during file upload.
    if ($this->file_upload_access === TRUE) {
      return;
    }

    // A template file has been generated and is ready for download.
    $importer_id = $this->pluginDefinition['id'];

    // Only the header names are needed for making the template file, so pull
    // them out into a new array.
    $column_headers = array_column($this->headers, 'name');

    // File types 'file_types' annotation definition of this importer.
    // The first item in the definition list will be used as the primary
    // file extension of the template file.
    // File MIME type and delimiter are based on mapping information defined
    // in the validator base and file types validator trait.
    $file_extensions = $this->plugin_definition['file_types'];

    $this->data_file_url = $this->service_FileTemplate
      ->generateFile($importer_id, $column_headers, $file_extensions);

    // Additional notes to the headers.
    $notes = 'To ensure proper file processing and organization, it is
    important that your data file includes a header.';

    // Render the header and notes/lists in a template and use the file link as
    // the value to href attribute of the link to download a template file.
    $supported_file_extensions = implode(', ', $file_extensions);

    $build = [
      '#theme' => 'describe_header_window',
      '#data' => [
        'headers' => $this->headers,
        'file_extensions' => $supported_file_extensions,
        'notes' => $notes,
        'template_file' => $this->data_file_url,
      ],
    ];

    return $this->service_Renderer->renderInIsolation($build);
  }

  /**
   * Build launchpad metadata details (no controls) render array.
   *
   * This creates a reusable section that summarizes the metadata inputs to the
   * importer, namely, Research Experiment and Genus.
   *
   * @param array $metadata_payload
   *   Phenotypes importer metadata payload.
   *   @see Drupal\trpcultivate_phenotypes\Plugin\TripalImporter\TripalCultivatePhenotypesImporter::REQUIRED_METADATA_KEYS
   *
   * @return array
   *   Render array containing an icon, a title text, the research experiment
   *   name, genus name, and optional reset form link (titled change).
   */
  protected function buildMetadataInputSummary(array $metadata_payload): array {

    $metadata_summary = [];

    $metadata_summary_wrapper = 'metadata_summary_wrapper';
    $metadata_summary[$metadata_summary_wrapper] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['tcp-' . $metadata_summary_wrapper]],
      'content' => [
        'fa_check' => [
          '#type' => 'html_tag',
          '#tag' => 'i',
          '#attributes' => ['class' => ['fa-regular', 'fa-circle-check']],
        ],
        'title' => [
          '#type' => 'html_tag',
          '#tag' => 'small',
          '#value' => 'Upload phenotypes to Research Experiment and Genus:',
        ],
        'project_name' => [
          '#type' => 'html_tag',
          '#tag' => 'h6',
          '#value' => ChadoProjectAutocompleteController::getProjectName((int) $metadata_payload['project_id']),
        ],
        'genus' => [
          '#type' => 'html_tag',
          '#tag' => 'span',
          '#value' => '<small class="marker">' . $metadata_payload['genus'] . '</small>&nbsp;',
          '#attributes' => ['title' => 'Genus', 'class' => ['views-field']],
        ],
        'change_link' => [
          '#type' => 'link',
          '#title' => '(change)',
          '#url' => Url::fromRoute('<current>'),
          '#access' => !$this->file_upload_access,
          '#attributes' => [
            'title' => 'Clear this form and enter a new research experiment and genus.',
            'onclick' => 'return confirm(\'Are you sure you want to proceed?\')',
          ],
        ],
      ],
    ];

    // Render other metadata items - data type and backup.
    if ($this->file_upload_access === TRUE) {
      // @TODO: reference the phenotype service mapping property.
      $data_type_mapping = ['raw' => 'unpublished', 'analyzed' => 'published'];

      $metadata_summary[$metadata_summary_wrapper]['content']['data_type'] = [
        '#type' => 'html_tag',
        '#tag' => 'span',
        '#value' => '- <u>' . Ucfirst($data_type_mapping[$metadata_payload['data_type']]) . '</u>',
      ];

      $metadata_summary[$metadata_summary_wrapper]['content']['backup'] = [
        '#type' => 'html_tag',
        '#tag' => 'i',
        '#access' => (bool) $metadata_payload['backup'],
        '#attributes' => [
          'title' => 'Create a backup for user after upload',
          'class' => ['fa-regular', 'fa-file-lines', 'tcp-context-icon'],
        ],
      ];
    }

    return $metadata_summary;
  }

  /**
   * Load all oragnism.
   *
   * Retrieve all distinct genus for use as default select options in genus
   * select field instead of pulling all configured genus. This is to allow the
   * project autocomplete field to suggest project not configured for phenotypes
   * since the field has no restriction on projects being suggested.
   *
   * @return array
   *   An array of genus.
   */
  protected function loadDefaultGenusOptions(): array {

    $organism = $this->chado_connection->select('1:organism', 'o')
      ->fields('o', ['genus'])
      ->orderBy('genus')
      ->distinct()
      ->execute()
      ->fetchAllKeyed(0, 0);

    return $organism ?: [];
  }

  /**
   * Strip the PkeyId from the returned value of project autocomplete.
   *
   * Format: Project/Research Experiment name (PkeyId)
   *
   * @param string $value
   *   The value returned by project autocomplete field.
   *
   * @return string
   *   The text value without the PkeyId.
   */
  protected function stripPkeyIdFromAutocompleteValue(string $value): string {

    if ($value) {
      $value = trim(preg_replace('/\([0-9]\)$/', '', $value));
    }

    return $value;
  }

  /**
   * Decode metadata input payload.
   *
   * @param string $metadata_payload
   *   A Base64-encoded string representation of a comma-comma separated value
   *   comprising of the project_id, genus, data type, and backup.
   *
   * @return array
   *   The metadata payload items as an associative array keyed by project_id,
   *   genus, data_type, and backup.
   *
   * @throws \InvalidArgumentException
   *   - If metadata payload is an empty array.
   *   - If metadata payload items does not match expected number of items.
   */
  public static function decodeMetadataPayload(string $metadata_payload) {

    if (empty($metadata_payload)) {
       throw new \InvalidArgumentException(
        'Invalid metadata payload: the metadata payload provided is an empty list.'
      );
    }

    $required_metadata_keys = self::REQUIRED_METADATA_KEYS;
    $raw_metadata = explode(',', base64_decode($metadata_payload));

    if (count($raw_metadata) !== count($required_metadata_keys)) {
      throw new \InvalidArgumentException(
       'Invalid metadata payload item count: the metadata payload provided does not contain expected items.'
     );
    }

    $metadata = [];

    foreach ($required_metadata_keys as $i => $key) {
      $metadata[$key] = $raw_metadata[$i];
    }

    return $metadata;
  }

  /**
   * Encode metadata input payload.
   *
   * @param array $metadata_payload
   *   The metadata payload items as an associative array keyed by project_id,
   *   genus, data_type, and backup.
   *
   * @return array
   *   A Base64-encoded string representation of a comma-comma separated value
   *   comprising of the project_id, genus, data type, and backup.
   *
   * @throws \InvalidArgumentException
   *   - If metadata payload is an empty array.
   */
  public static function encodeMetadataPayload(array $metadata_payload) {

    if (empty($metadata_payload)) {
       throw new \InvalidArgumentException(
        'Invalid metadata payload: the metadata payload provided is an empty array value.'
      );
    }

    $metadata = [];

    foreach (self::REQUIRED_METADATA_KEYS as $key) {
      $metadata[] = $metadata_payload[$key];
    }

    return base64_encode(implode(',', $metadata));
  }

}
