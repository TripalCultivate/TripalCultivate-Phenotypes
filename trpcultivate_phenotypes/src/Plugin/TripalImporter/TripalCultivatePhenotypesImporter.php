<?php

namespace Drupal\trpcultivate_phenotypes\Plugin\TripalImporter;

use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Messenger\Messenger;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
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

    $form = parent::form($form, $form_state);

    $request = $this->service_RequestStack->getCurrentRequest();
    $context = $request->query->get('context', NULL);
    $file_upload_access = TRUE;

    // Launchpad - has no context.
    if (is_null($context) || empty($context)) {
      $this->buildImporterLaunchpad($form, $form_state);
      $upload_access = FALSE;
    }

    // Pre-upload check.
    $preupload = $request->query->get('preupload', NULL);
    if ($preupload === 'yes') {
      $this->buildImporterPreuploadPage($form);
      $upload_access = FALSE;
    }

    // File upload - has context.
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
  public function buildImporterLaunchpad(array &$form, FormStateInterface $form_state) {
    dpm('launchpad');
  }

  /**
   * Page that make up the pre-upload file readiness check.
   */
  public function buildImporterPreuploadPage(array &$form) {
    dpm('preupload');
  }

}
