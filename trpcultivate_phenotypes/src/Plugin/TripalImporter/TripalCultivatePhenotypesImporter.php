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

    // REMOVE ON FINAL VERSION:
    $form['#cache']['max-age'] = 0;

    $form = parent::form($form, $form_state);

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

    $main_wrapper = 'main_wrapper';
    $form[$main_wrapper] = [
      '#type' => 'container',
      '#attributes' => ['id' => 'tcp-' . $main_wrapper],
      'content' => [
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
      ]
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
    $genus_options = [];
    $project = $form_state->getValue('project', '');

    if ($project) {
      $genus_options = ['Lens' => 'Lens'];
    }

    // Field wrapper for genus select element.
    $form[$main_wrapper][$metadata_container]['genus_wrapper'] = [
      '#type' => 'container',
      '#attributes' => [
        'style' => 'width: 20%; position: absolute; right: var(--gin-spacing-m); top: 34%;',
      ],
    ];

    $form[$main_wrapper][$metadata_container]['genus_wrapper']['genus'] = [
      '#type' => 'select',
      '#title' => 'Select a Genus',
      '#title_display' => 'invisible',
      '#options' => $genus_options,
      '#empty_option' => 'Select a Genus',
      '#attributes' => ['style' => 'width: 100%'],
      '#ajax' => [
        'callback' => [$this, 'buildPreLaunchPanels'],
        'wrapper' => 'tcp-',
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

    // Container for column header window and pre-launch check panel.
    $prelaunch_details = 'prelaunch_details';
    $form[$main_wrapper][$prelaunch_details]['template_file_panel'] = [
      '#type' => 'details',
      '#title' => 'Data Collection Template File',
      '#open' => FALSE,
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

    return $form['main_wrapper'];
  }

  /**
   * AJAX callback: update and referesh launchpad to build upload panels.
   */
  public function buildPreLaunchPanels(array &$form, FormStateInterface $form_state) {

    return $form['main_wrapper'];
  }

}
