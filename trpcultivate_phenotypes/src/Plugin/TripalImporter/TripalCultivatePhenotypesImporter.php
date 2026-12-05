<?php

namespace Drupal\trpcultivate_phenotypes\Plugin\TripalImporter;

use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Messenger\Messenger;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\tripal\Services\TripalFileRetriever;
use Drupal\tripal\Services\TripalLogger;
use Drupal\tripal\TripalBackendPublish\PluginManager\TripalBackendPublishManager;
use Drupal\tripal\TripalImporter\Attribute\TripalImporter;
use Drupal\tripal_chado\Database\ChadoConnection;
use Drupal\tripal_chado\TripalImporter\ChadoImporterBase;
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
   */
  public function __construct(
    array $configuration,
    string $plugin_id,
    mixed $plugin_definition,
    ChadoConnection $chado_connection,
    Messenger $messenger,
    TripalLogger $tripal_logger,
    TripalFileRetriever $file_retriever,
    TripalBackendPublishManager $publish_manager,
    protected RequestStack $service_RequestStack,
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
      $container->get('request_stack'),
    );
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

    // Launchpad - has no metadata context.
    if (is_null($context) || empty($context)) {
      $file_upload_access = FALSE;
      $this->buildImporterLaunchpad($form, $form_state, $file_upload_access);
    }

    // Pre-upload check.
    $preupload = $request->query->get('preupload', NULL);
    if ($preupload === 'yes') {
      $this->buildImporterPreuploadPage($form);
      $file_upload_access = FALSE;
    }

    // File upload - has metadata context.
    $form['advanced']['#access'] = $file_upload_access;
    $form['file']['#access'] = $file_upload_access;

    return $form;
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

    $storage = $form_state->getStorage();

    $triggering_element = $form_state->getTriggeringElement();
    if ($triggering_element['#name'] == 'genus') {
      $storage[self::VALIDATION_RESULT] = ['1'];
      $form_state->setStorage($storage);
    }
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
  private function buildImporterLaunchpad(array &$form, FormStateInterface &$form_state, bool $file_upload_access) {

    $main_wrapper = self::MAIN_FORM_WRAPPER;

    $form[$main_wrapper]['content'] = [
      'help_container' => [
        '#type' => 'container',
        '#attributes' => ['style' => 'margin: 0 0 20px 0; text-align: right'],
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

    // Container for metadata fields.
    $metadata_container = 'metadata_container';
    $form[$main_wrapper][$metadata_container] = [
      '#type' => 'container',
      '#attributes' => [
        'style' => 'position: relative; border: 1px solid var(--gin-border-color); border-radius: var(--gin-border-m); padding: var(--gin-spacing-m);',
      ],
    ];

    $form[$main_wrapper][$metadata_container]['project'] = [
      '#type' => 'textfield',
      '#title' => 'Research Experiment and Genus <i class="fa-regular fa-circle-question"></i>',
      '#required' => TRUE,
      '#attributes' => [
        'title' => 'Enter the name of the research experiment your data was generated as part of.',
        'placeholder' => 'Research Experiment e.g., Nitrogen Fixing Field Trial',
        'onClick' => 'this.select()',
        'autofocus' => 'autofocus',
        'style' => 'width: 80%;'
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
        'event' => 'autocompleteclose',
        'disable-refocus' => TRUE,
        'speed' => 'slow',
        'effect' => 'none',
        'progress' => [
          'type' => 'fullscreen',
          'message' => '',
        ]
      ],
    ];

    // Genus select field:
    // Populate the genus field with genus configured for the experiment.
    $genus_options = ['Lens' => 'Lens', 'Triticum' => 'Triticum'];
    $project = $form_state->getValue('project', '');

    if ($project) {
      $genus_options = ['Lens' => 'Lens'];
    }

    // Field wrapper for genus select element.
    $form[$main_wrapper][$metadata_container]['genus_wrapper'] = [
      '#type' => 'container',
      '#attributes' => [
        'style' => 'width: 19.25%; position: absolute; right: var(--gin-spacing-m); top: 34%;',
      ],
    ];

    $form[$main_wrapper][$metadata_container]['genus_wrapper']['genus'] = [
      '#type' => 'select',
      '#name' => 'genus',
      '#title' => 'Select a Genus',
      '#title_display' => 'invisible',
      '#options' => $genus_options,
      '#empty_option' => 'Select a Genus',
      '#attributes' => ['style' => 'width: 100%'],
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
        ]
      ],
      '#states' => [
        'disabled' => [
          ':input[name="project"]' => ['value' => ''],
        ],
      ],
    ];

    $genus = $form_state->getValue('genus', '');

    // Container for column header window and pre-launch check panel.
    $prelaunch_details = 'prelaunch_details';
    $form[$main_wrapper][$prelaunch_details]['template_file_panel'] = [
      '#type' => 'details',
      '#title' => 'Data Collection Template File',
      '#open' => FALSE,
      'content' => [
        '#markup' => ($project && $genus) ? $this->describeUploadFileFormat() : '',
      ],
    ];

    $form[$main_wrapper][$prelaunch_details]['prelaunch_panel'] = [
      '#type' => 'details',
      '#title' => 'Upload Phenotypes',
      '#open' => TRUE,
      'content' => [
        'template' => [
          '#markup' => 'Please enter a research experiment and a genus.',
        ],
      ],
    ];
  }

  /**
   * Page that make up the pre-upload file readiness check.
   */
  public function buildImporterPreuploadPage(array &$form) {

    dpm('preupload');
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
