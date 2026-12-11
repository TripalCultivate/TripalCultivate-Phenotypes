<?php

namespace Drupal\trpcultivate_phenotypes\Form;

use Drupal\Core\Ajax\AjaxResponse;
use Drupal\Core\Ajax\CloseModalDialogCommand;
use Drupal\Core\Ajax\InvokeCommand;
use Drupal\Core\Ajax\RedirectCommand;
use Drupal\Core\Form\FormBase;
use Drupal\trpcultivate_phenotypes\Service\ExperimentPhenoComboService;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\tripal\Services\TripalLogger;
use Drupal\trpcultivate_phenotypes\Plugin\TripalImporter\TripalCultivatePhenotypesImporter;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Tripal Cultivate phenotypes importer pre-upload readiness check form.
 *
 * This form serves as a pre-upload verification step for phenotypes importer.
 * It requires the user to confirm that the data file they intend to upload has
 * been checked and that its column headers comply with the requirements.
 */
class PhenotypesImporterPreuploadCheckForm extends FormBase {

  /**
   * Constructs readiness check form.
   *
   * @param \Drupal\tripal\Services\TripalLogger $tripal_logger
   *   Tripal logger service.
   * @param \Drupal\trpcultivate_phenotypes\Service\ExperimentPhenoComboService $service_PhenoCombo
   *   Experiment PhenoCombo service.
   */
  public function __construct(
    protected TripalLogger $tripal_logger,
    protected ExperimentPhenoComboService $service_PhenoCombo
  ) {

  }

  /**
   * {@inheritDoc}
   */
  public static function create(ContainerInterface $container) {

    return new static(
      $container->get('tripal.logger'),
      $container->get('trpcultivate_phenotypes.pheno_combo'),
    );
  }

  /**
   * {@inheritDoc}
   */
  public function getFormId() {

    return 'pheno_importer_preupload_check';
  }

  /**
   * {@inheritDoc}
   *
   * @param string $metadata_payload
   *   The importer payload containing references to the active experiment and
   *   genus, which are used to determine the required column headers.
   */
  public function buildForm(array $form, FormStateInterface $form_state, string|null $metadata_payload = NULL) {

    if ($metadata_payload === NULL) {
      $this->tripal_logger
        ->error('Missing metadata payload: please check if phenotypes importer has submitted values.');
      throw new NotFoundHttpException();
    }

    $metadata = TripalCultivatePhenotypesImporter::decodeMetadataPayload($metadata_payload);
    $project_id = $metadata['project_id'] ?? '';
    $genus = $metadata['genus'] ?? '';

    if (empty($project_id) && empty($genus)) {
      $this->tripal_logger
        ->error('Missing project/genus metadata input: please check if phenotypes importer has submitted values for project or genus.');
      throw new NotFoundHttpException();
    }

    $data_type_mapping = [
      'raw' => 'unpublished',
      'analyzed' => 'published',
    ];

    $data_type = $metadata['data_type'] ?? '';
    if (!array_key_exists($metadata['data_type'], $data_type_mapping)) {
      $this->tripal_logger
        ->error('unsupported data type metadata input: please check if phenotypes importer has submitted values for data type.');
      throw new NotFoundHttpException();
    }

    $form['#attached']['library'] = ['trpcultivate_phenotypes/importer-launchpad'];

    $passport_data_columns = TripalCultivatePhenotypesImporter::PASSPORT_DATA_COLUMNS;
    $this->service_PhenoCombo->setExperiment($project_id);
    $experiment_phenocombos = $this->service_PhenoCombo
      ->getAllExperimentPhenoCombos($genus, ['format' => 'header']);

    $this->messenger()
      ->addStatus('Please verify that your phenotype data file meets the column header requirements.');

    $modalwin_wrapper = 'modalwin_wrapper';
    $form[$modalwin_wrapper] = [
      '#type' => 'container',
      '#attributes' => ['id' => 'tcp-' . $modalwin_wrapper]
    ];

    $form[$modalwin_wrapper]['messages'] = [
      '#type' => 'status_messages',
    ];

    $header_wrapper = 'header_wrapper';
    $form[$modalwin_wrapper][$header_wrapper] = [
      '#type' => 'container',
      '#attribtues' => ['class' => ['container-inline']],
    ];

    $form[$modalwin_wrapper][$header_wrapper]['header_count'] = [
      '#type' => 'container',
      'content' => [
        '#markup' => '20 <span>Column</span> <span>Headers</span>',
      ],
    ];

    $form[$modalwin_wrapper][$header_wrapper]['goto_upload'] = [
      '#type' => 'container',
      'content' => [
        'label' => [
          '#markup' => '<small>My data file meets all requirements</small>'
        ],
        'link' => [],
      ],
    ];

    return $form;
  }

  /**
   * {@inheritDoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {

  }
}
