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
    $this->service_PhenoCombo->setExperiment($metadata['project_id']);
    $experiment_phenocombos = $this->service_PhenoCombo
      ->getAllExperimentPhenoCombos($metadata['genus'], ['format' => 'header']) ?? [];

    $column_headers = array_merge($passport_data_columns, $experiment_phenocombos);

    $this->messenger()
      ->addStatus(
        $this->t(
          'Please verify that your <u>@data_type</u> phenotype data file meets the column header requirements.',
          ['@data_type' => ucfirst($data_type_mapping[$data_type])]
        )
      );

    $modalwin_header_wrapper = 'modalwin_header_wrapper';
    $form[$modalwin_header_wrapper] = [
      '#type' => 'container',
      '#attributes' => ['id' => 'tcp-' . $modalwin_header_wrapper],
    ];

    $form[$modalwin_header_wrapper]['messages'] = [
      '#type' => 'status_messages',
    ];

    $form[$modalwin_header_wrapper]['header_requirements'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['container-inline']],
      'content' => [
        'count_wrapper' => [
          '#type' => 'container',
          'content' => [
            '#markup' => '<h4><i class="fa-solid fa-table-columns"></i>' . count($column_headers) . ' Column Headers</h4>',
          ],
        ],
        'button_wrapper' => [
          '#type' => 'link',
          '#title' => [
            '#markup' => '<i class="fa-solid fa-circle-check"></i> ' . 'Continue to File Upload'
          ],
          '#url' => Url::fromRoute('<front>'),
          '#attributes' => [
            'class' => ['button', 'button--small', 'button--primary'],
          ],
        ],
      ],
    ];

    // A reminder that that first seven columns are passport data column headers
    // and must be in the order as listed.
    $ordinals = ['st', 'nd', 'rd', 'th', 'th', 'th', 'th'];

    $rows = [];
    foreach ($column_headers as $i => $column_header) {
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
        [
          'data' => [
            '#markup' => '<i class="fa-solid fa-check"></i>'
          ]
        ],
      ];
    }

    $form['preupload_content'] = [
      '#type' => 'container',
      '#attributes' => ['id' => 'tcp-preupload-content'],
      'content' => [
        'headers_summary_table' => [
          '#type' => 'table',
          '#header' => [],
          '#rows' => $rows,
          '#attributes' => ['class' => ['tcp-summary-table']],
          '#allowed_tags' => ['i', 'span', 'small'],
        ],
        'preupload' => [
          '#type' => 'container',
          '#attributes' => ['id' => 'tcp-modalwin-footer'],
        ],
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
