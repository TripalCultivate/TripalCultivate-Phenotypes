/**
 * @file
 * Manage phenotypes importer launchpad events.
 *
 * @see src/form/PhenotypesImporterPreuploadCheckForm.php
 */

(function (Drupal, once) {

  Drupal.behaviors.importerLaunchpad = {
    attach(context, settings) {

      // On scroll, allow user to proceed to file upload.
      once('goto-file-upload', '#tcp-upload-ready', context)
        .forEach((element) => {

        }
      );
    }

  };
})(Drupal, once);
