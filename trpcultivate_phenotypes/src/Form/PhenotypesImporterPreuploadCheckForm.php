<?php

namespace Drupal\trpcultivate_phenotypes\Form;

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
   *   genus, which are used to determine the required column headers and other
   *   user inputs for context.
   *   @see trpcultivate_phenotypes.routing.yml
   */
  public function buildForm(array $form, FormStateInterface $form_state, string|null $metadata_payload = NULL) {

    if ($metadata_payload === NULL) {
      $this->tripal_logger->error(
        'Missing metadata payload: please verify that Phenotypes Importer has submitted the required values.'
      );
      throw new NotFoundHttpException();
    }

    $metadata = TripalCultivatePhenotypesImporter::decodeMetadataPayload($metadata_payload);

    $project_id = $metadata['project_id'] ?? '';
    $genus = $metadata['genus'] ?? '';

    if (empty($project_id) && empty($genus)) {
      $this->tripal_logger->error(
        'Missing project/genus metadata input: please verify that Phenotypes Importer has submitted values for research experiment/genus.'
      );
      throw new NotFoundHttpException();
    }

    // @TODO: reference the phenotype service mapping property.
    $data_type_mapping = ['raw' => 'unpublished', 'analyzed' => 'published'];

    $data_type = $metadata['data_type'] ?? '';
    if (!array_key_exists($metadata['data_type'], $data_type_mapping)) {
      $this->tripal_logger->error(
        'Unsupported data type metadata input. Use [' . implode(',', array_keys($data_type_mapping)) . ']'
      );
      throw new NotFoundHttpException();
    }

    $form['#attached']['library'] = ['trpcultivate_phenotypes/importer-launchpad'];

    // Assemble the column headers where the passport data headers are the first
    // seven items followed by PhenoCombo labels.
    $this->service_PhenoCombo->setExperiment($metadata['project_id']);
    $experiment_phenocombos = $this->service_PhenoCombo
      ->getAllExperimentPhenoCombos($metadata['genus'], ['format' => 'header']) ?? [];

    $column_headers = array_merge(
      TripalCultivatePhenotypesImporter::PASSPORT_DATA_COLUMNS,
      $experiment_phenocombos
    );

    // Modal window setup: a brief friendly reminder, a title with the continue
    // button, and the list of column headers for review.
    $button_note = ($metadata['client'] == TripalCultivatePhenotypesImporter::CLIENT_LAUNCHPAD)
      ? 'Scroll up/down to review the column headers and activate the Continue button.'
      : 'Click [X] button to close the window.';

    $this->messenger()->addStatus(
      $this->t(
        'Please verify that your <u>@data_type</u> phenotype data file meets the column header requirements. @button_note',
        [
          '@data_type' => ucfirst($data_type_mapping[$data_type]),
          '@button_note' => $button_note,
        ]
      )
    );

    // Header section of the modal window containing the reminder, column count
    // and the continue button.
    $modalwin_header_wrapper = 'modalwin_header_wrapper';
    $form[$modalwin_header_wrapper] = [
      '#type' => 'container',
      '#attributes' => ['id' => 'tcp-' . $modalwin_header_wrapper],
      'content' => ['messages' => ['#type' => 'status_messages']],
    ];

    // This button link is disabled on load but will activate upon scroll event,
    // inaccessible in the file upload page.
    $importer_route = TripalCultivatePhenotypesImporter::PHENOTYPE_IMPORTER_ROUTE;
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
        'button_link' => [
          '#type' => 'link',
          '#access' => $metadata['client'] === TripalCultivatePhenotypesImporter::CLIENT_LAUNCHPAD ? TRUE : FALSE,
          '#title' => [
            '#markup' => 'Continue to File Upload <i class="fa-solid fa-arrow-up-right-from-square"></i>',
          ],
          '#url' => Url::fromRoute(
            $importer_route['route'],
            ['plugin_id' => $importer_route['plugin_id']],
            ['query' => ['payload' => $metadata_payload]],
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

    $form['preupload_content'] = [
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

    return $form;
  }

  /**
   * {@inheritDoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {

  }
}
