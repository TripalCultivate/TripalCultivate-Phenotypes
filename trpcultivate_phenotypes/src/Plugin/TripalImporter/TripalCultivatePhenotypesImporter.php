<?php

namespace Drupal\trpcultivate_phenotypes\Plugin\TripalImporter;

use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Messenger\Messenger;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\tripal\Services\TripalFileRetriever;
use Drupal\tripal\Services\TripalLogger;
use Drupal\tripal\TripalBackendPublish\PluginManager\TripalBackendPublishManager;
use Drupal\tripal\TripalImporter\Attribute\TripalImporter;
use Drupal\tripal_chado\Controller\ChadoProjectAutocompleteController;
use Drupal\tripal_chado\Database\ChadoConnection;
use Drupal\tripal_chado\TripalImporter\ChadoImporterBase;
use Drupal\trpcultivate\TripalCultivateValidator\TripalCultivateValidatorManager;
use Drupal\trpcultivate_phenotypes\Plugin\Validators\ProjectGenusMatch;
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
   file_types: ['tsv'],
   label: new TranslatableMarkup('Tripal Cultivate: Phenotypes Importer'),
   description: new TranslatableMarkup('Loads published and unpublished phenotypic data into the system.'),
   upload_description: new TranslatableMarkup('Please provide a data file.'),
   upload_title: new TranslatableMarkup('Phenotypic Data File*'),
   button_text: new TranslatableMarkup('Import'),
   file_upload: TRUE,
   file_required: TRUE,
   use_button: FALSE,
   use_analysis: FALSE,
   require_analysis: FALSE,
   submit_disabled: FALSE,
   file_local: FALSE,
   file_remote: FALSE,
   cardinality: 1,
   menu_path: '',
   callback: '',
   callback_path: '',
  )]
class TripalCultivatePhenotypesImporter extends ChadoImporterBase implements ContainerFactoryPluginInterface {

  /**
   * The key to reference the validation result array in Drupal storage system.
   *
   * @var string
   */
  private const VALIDATION_RESULT = 'validation_result';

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
   */
  private $headers = [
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
   * The name of the main wrapper element.
   *
   * @var string
   */
  protected const MAIN_FORM_WRAPPER = 'main_wrapper';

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
   * @param \Drupal\Core\Routing\RouteMatchInterface $route_match
   *   Drupal Route Match service.
   * @param \Drupal\trpcultivate\TripalCultivateValidator\TripalCultivateValidatorManager $service_validatorPluginManager
   *   The TripalCultivate validator plugin manager.
   * @param Drupal\trpcultivate_phenotypes\Service\TripalCultivatePhenotypesGenusProjectService $service_GenusProject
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
   */
  public function form($form, &$form_state) {

    $form = parent::form($form, $form_state);

    // AJAX library dependencies.
    $form['#attached']['library'] = [
      'core/drupal.dialog',
      'core/drupal.dialog.ajax',
      'trpcultivate/describe-header-window',
      'trpcultivate_phenotypes/importer-launchpad',
    ];

    // REMOVE ON FINAL VERSION:
    $form['#cache']['max-age'] = 0;

    $main_wrapper = self::MAIN_FORM_WRAPPER;
    $form[$main_wrapper] = [
      '#type' => 'container',
      '#attributes' => ['id' => 'tcp-' . $main_wrapper],
    ];

    // Validation result window.
    $storage = $form_state->getStorage();
    $validation_result = $storage[self::VALIDATION_RESULT] ?? '';
    if ($validation_result) {
      $form['main_wrapper']['validation_result'] = [
        '#type' => 'inline_template',
        '#theme' => 'validation_result_window',
        '#data' => ['validation_result' => $validation_result],
        '#weight' => -100,
      ];
    }

    $request = $this->service_RequestStack->getCurrentRequest();
    $context = $request->query->get('context', NULL);
    $file_upload_access = TRUE;

    // Build launchpad. The importer has not metadata context.
    if (is_null($context) || empty($context)) {
      $this->buildImporterLaunchpad($form, $form_state);
      $file_upload_access = FALSE;
    }

    // Pre-launch readiness check.
    $preupload = $request->query->get('preupload', NULL);
    if ($preupload === 'yes') {
      $this->buildImporterPreuploadPage($form);
      $file_upload_access = FALSE;
    }

    // Build Tripal Importer. The importer has metadata context.
    $form['advanced']['#access'] = $file_upload_access;
    $form['file']['#access'] = $file_upload_access;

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
   * Form elements that make up the importer launchpad.
   */
  protected function buildImporterLaunchpad(array &$form, FormStateInterface &$form_state) {

    $main_wrapper = self::MAIN_FORM_WRAPPER;

    $fa_help = '<i class="fa-regular fa-circle-question" title="%s"></i>';

    // The main wrapper element that holds all active field elements and
    // launchpad panels used for AJAX references. The Help link is included as
    // content within this container.
    $form[$main_wrapper]['content'] = [
      'help_container' => [
        '#type' => 'container',
        '#attributes' => ['id' => 'tcp-main-wrapper'],
        'content' => [
          'help_link' => [
            '#type' => 'link',
            '#title' => 'Need Help',
            '#url' => Url::fromRoute('<front>'),
          ],
          'help_icon' => [
            '#type' => 'html_tag',
            '#tag' => 'i',
            '#attributes' => [
              'class' => ['fa-solid', 'fa-circle-question', 'fa-lg'],
            ],
          ],
        ],
      ],
    ];

    // Container for metadata fields, including Research Experiment and Genus.
    $metadata_container = 'metadata_container';
    $form[$main_wrapper][$metadata_container] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['tcp-metadata-field-container']],
    ];

    // Research Experiment: An autocomplete field. A name or title input filters
    // the Genus field to show only genus configured for that experiment.
    $project = $form_state->getValue('project', '');
    $form[$main_wrapper][$metadata_container]['project'] = [
      '#type' => 'textfield',
      '#name' => 'project',
      '#title' => 'Research Experiment and Genus '
        . sprintf(
          $fa_help,
          'Enter the name of the research experiment your data was generated as part of then select the genus for the germplasm represented within the data being uploaded. This genus must be configured for the selected Research Experiment. Please contact the site administrator if you do not see the intended genus.'
        ),
      '#required' => TRUE,
      '#maxlength' => 255,
      '#attributes' => [
        'title' => 'Enter the name of the research experiment your data was generated as part of.',
        'placeholder' => 'Research Experiment e.g., AGILE: Application of Genomic Innovation in the Lentil Economy',
        'onClick' => 'this.select()',
        'autofocus' => 'autofocus',
      ],
      '#autocomplete_route_name' => 'tripal_chado.generic_autocomplete',
      '#autocomplete_route_parameters' => [
        'type_id' => 0,
        'match_limit' => 5,
        'base_table' => 'project',
        'column_name' => 'name',
        'type_column' => 'x',
        'property_table' => 'project',
      ],
      '#ajax' => [
        'callback' => [$this, 'populateGenusField'],
        'wrapper' => 'tcp-' . $main_wrapper,
        'event' => 'autocompleteclose change',
        'disable-refocus' => TRUE,
        'speed' => 'slow',
        'effect' => 'none',
        'progress' => [
          'type' => 'fullscreen',
          'message' => '',
        ],
      ],
    ];

    // Genus: A select field. Changing to a genus will trigger the experiment-
    // specific data file template and pre-launch check panels to update.
    $genus_options = $this->loadDefaultGenusOptions();
    if (empty($genus_options)) {
      throw new \Exception('No organism: the site has no organism.');
    }

    $project_id = '';
    if ($project) {
      $project_id = ChadoProjectAutocompleteController::getPkeyId($project);
      $project_genus = $this->service_GenusProject->getGenusOfProject($project_id);
      $genus_options = empty($project) ? [] : array_combine($project_genus, $project_genus);
    }

    // Field wrapper for genus select element used to position the genus inline
    // with the research experiment autocomplete field.
    $form[$main_wrapper][$metadata_container]['genus_wrapper'] = [
      '#type' => 'container',
      '#attributes' => [
        'class' => ['tcp-right-align-element'],
      ],
    ];

    $genus = $form_state->getValue('genus', 0);
    $form[$main_wrapper][$metadata_container]['genus_wrapper']['genus'] = [
      '#type' => 'select',
      '#name' => 'genus',
      '#title' => 'Select a Genus',
      '#title_display' => 'invisible',
      '#options' => $genus_options,
      '#empty_option' => 'Select a Genus',
      '#default_value' => $genus,
      '#states' => [
        'disabled' => [
          ':input[name="project"]' => ['value' => ''],
        ],
      ],
      '#element_validate' => [
        [$this, 'projectGenusValidate']
      ],
      '#ajax' => [
        'callback' => [$this, 'buildPreLaunchPanels'],
        'wrapper' => 'tcp-' . $main_wrapper,
        'event' => 'change',
        'disable-refocus' => TRUE,
        'speed' => 'slow',
        'effect' => 'none',
        'progress' => [
          'type' => 'fullscreen',
          'message' => '',
        ],
      ],
    ];

    $upload_metadata_met = ($project && $genus) ? TRUE : FALSE;

    $storage = $form_state->getStorage();
    $validation_result = $storage[self::VALIDATION_RESULT]['project_genus_match'] ?? '';

    // The following elements (html details) are panels to display the
    // experiment-specific data file template and pre-launch details check. File
    // template panel appears before the launchpad.
    $template_details = 'template_details';
    $form[$main_wrapper][$template_details] = [
      '#type' => 'details',
      '#title' => 'Data Collection Template File',
      '#open' => FALSE,
      '#attributes' => ['id' => 'tcp-datatemplate-details'],
      'content' => [
        'default' => [],
      ],
    ];

    if ($upload_metadata_met === TRUE && empty($validation_result)) {
      $datatemplate_headers = [
        '#markup' => $this->describeUploadFileFormat(),
        'quick_download_template' => [
          '#type' => 'link',
          '#title' => 'Download Template File',
          '#url' => URL::fromRoute('<front>'),
          '#attributes' => [
            'class' => ['button', 'button--small', 'tcp-details-header-button'],
          ],
        ],
      ];

      $form[$main_wrapper][$template_details]['content'] = $datatemplate_headers;
    }

    $launchpad_details = 'launchpad_details';
    $form[$main_wrapper][$launchpad_details] = [
      '#type' => 'details',
      '#title' => 'Upload Phenotypes',
      '#open' => TRUE,
      '#attributes' => ['id' => ['tcp-launchpad-details']],
      'content' => [
        'default' => [
          '#markup' => 'Please enter a Research Experiment and select its corresponding Genus to proceed.',
        ],
      ],
    ];

    if ($upload_metadata_met === TRUE && empty($validation_result)) {
      $launchpad_metadata = $this->buildLaunchpadMetadata(
        $this->stripPkeyIdFromAutocompleteValue($project),
        $genus,
        $enable_change = TRUE
      );

      // Build launchpad controls.
      $launchpad_controls = [];

      $controls_wrapper = 'controls_wrapper';
      $launchpad_controls[$controls_wrapper] = [
        '#type' => 'container',
        '#attributes' => ['class' => ['container-inline', 'tcp-launchpad-controls']],
      ];

      // Left-side controls placement, including the option to create a backup.
      $controls_left = 'controls_align_left';
      $launchpad_controls[$controls_wrapper][$controls_left] = [
        '#type' => 'container',
        'content' => [
          'title' => [
            '#markup' => 'Create a backup for user after upload '
            . sprintf($fa_help, 'Create a backup of the data file provided in the user account specified below once the upload is complete.')
            . '<br />',
          ],
        ],
      ];

      $launchpad_controls[$controls_wrapper][$controls_left]['create_backup'] = [
        '#type' => 'checkbox',
        '#title' => '<i class="fa-regular fa-user fa-lg"></i>' . $this->service_UserAccount->getAccountName(),
        '#title_display' => 'after',
        '#default_value' => 1,
        '#attributes' => [
          'onclick' => 'if (!this.checked && !confirm(\'Are you sure you want to uncheck this?\')) { this.checked = true; }',
        ],
      ];

      // Right-side controls placement, including data type radio button and
      // continue to file upload button.
      $controls_right = 'controls_align_right';
      $launchpad_controls[$controls_wrapper][$controls_right] = [
        '#type' => 'container',
        '#attributes' => ['class' => 'container-inline'],
        'content' => [
          'title' => [
            '#markup' => 'Data type '
            . sprintf($fa_help, 'Select the phenotype data type your are uploading. Choose Published if the data has been processed and sanitized for publication; otherwise, choose Unpublished.')
            . '<br />',
          ],
        ],
      ];

      // @TODO: using phenotype CRUD service data type - module mapping array,
      // check the module corresponding to a data type and create an option only
      // if the module for the data type is enabled.
      $launchpad_controls[$controls_wrapper][$controls_right]['data_type'] = [
        '#type' => 'radios',
        '#title' => NULL,
        '#title_display' => 'invisible',
        '#description' => NULL,
        '#theme_wrappers' => [],
        '#default_value' => 'raw',
        '#options' => [
          'raw' => 'Unpublished',
          'analyzed' => 'Published',
        ],
        '#prefix' => '<div id="tcp-segmented-button-wrapper"><div id="tcp-segmented-button">',
        '#suffix' => '</div></div>',
      ];

      $launchpad_controls[$controls_wrapper][$controls_right]['goto_upload'] = [
        '#type' => 'link',
        '#title' => 'Continue to File Upload',
        '#url' => Url::fromRoute('<front>'),
        '#attributes' => [
          'style' => 'margin: 0;',
          'class' => ['button', 'button--primary', 'button--small'],
          'target' => '_blank',
        ],
      ];

      $form[$main_wrapper][$launchpad_details]['content'] = $launchpad_metadata + $launchpad_controls;
    }
  }

  /**
   * Build launchpad metadata details (no controls) render array.
   *
   * This creates a reusable section that summarizes the metadata inputs to the
   * importer, namely, Research Experiment and Genus.
   *
   * @param string $project_name
   *   The name or title of the research experiment.
   * @param string $genus
   *   The name of the genus.
   * @param bool $enable_change
   *   Indicate whether the summary contains a link to reset the launchpad form.
   *   Default to TRUE, add a reset link.
   *
   * @return array
   *   Render array containing an icon, a title text, the research experiment
   *   name, genus name, and optional reset form link (titled change).
   */
  protected function buildLaunchpadMetadata(string $project_name, string $genus, bool $enable_change = TRUE): array {

    $launchpad_metadata = [];

    $launchpad_metadata['metadata_container'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['tcp-launchpad-metadata']],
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
          '#value' => $project_name,
        ],
        'genus' => [
          '#type' => 'html_tag',
          '#tag' => 'span',
          '#value' => '<small class="marker">' . $genus . '</small>&nbsp;',
          '#attributes' => ['class' => ['views-field']],
        ],
        'change_link' => [
          '#type' => 'link',
          '#title' => '(change)',
          '#url' => Url::fromRoute('<current>'),
          '#access' => $enable_change,
          '#attributes' => [
            'onclick' => 'return confirm(\'Are you sure you want to proceed?\')',
          ],
        ],
      ],
    ];

    return $launchpad_metadata;
  }

  /**
   * Load all oragnism.
   *
   * Retrieve all distinct genus for use as default select options in genus
   * select field instead of pulling all configured genus. This is to allow the
   * project autocomplete field to suggest project not configured for phenotypes
   * since the field has no restriction on projects being suggested.
   *
   * @return void
   */
  protected function loadDefaultGenusOptions() {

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
   * Page that make up the pre-upload file readiness check.
   */
  public function buildImporterPreuploadPage(array &$form) {

    dpm('preupload');
  }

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

    $triggering_element = $form_state->getTriggeringElement();

    if ($triggering_element['#name'] == 'genus') {
      $validator = 'project_genus_match';
      $failures = [];

      $form_state_values = $form_state->getValues();

      // Ignore validation if genus is not set. This could be selecting the
      // default option of 'Select a Genus'.
      if (empty($form_state_values['genus'])) {
        return;
      }

      $form_state_values['project'] = $this->stripPkeyIdFromAutocompleteValue($form_state_values['project']);

      $failures[$validator] = $this->service_validatorPluginManager
        ->createInstance($validator)
        ->validateMetadata($form_state_values);

      if ($failures[$validator]['valid'] === FALSE) {
        $validation_feedback = [];

        $validation_feedback[$validator] = [
          'title' => 'Research Experiment exists and has been configured with selected genus',
          'status' => 'fail',
        ];

        $validation_feedback[$validator]['details'] = ProjectGenusMatch::processItemWithSimpleList(
          $failures[$validator],
          ['project' => 'Research Experiment'],
        );

        $storage = $form_state->getStorage();
        $storage[self::VALIDATION_RESULT] = $validation_feedback;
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
   * AJAX callback: update and referesh launchpad to build upload panels.
   */
  public function buildPreLaunchPanels(array &$form, FormStateInterface &$form_state) {

    return $form[self::MAIN_FORM_WRAPPER];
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

    $file_link = '#';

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
        'template_file' => $file_link,
      ],
    ];

    return \Drupal::service('renderer')->renderInIsolation($build);
  }

}
