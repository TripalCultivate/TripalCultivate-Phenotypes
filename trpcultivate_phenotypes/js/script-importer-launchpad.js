/**
 * @file
 * Manage phenotypes importer launchpad events.
 */

(function (Drupal, once) {

  Drupal.behaviors.importerLaunchpad = {
    attach(context, settings) {

      // On scroll to scan column header, allow user to continue to file upload.
      // @see src/form/PhenotypesImporterPreuploadCheckForm.php
      once('enable-button-on-scroll', '#tcp-upload-ready-button', context)
        .forEach((button) => {

          const modal_win = button.closest('#drupal-modal');

          modal_win.addEventListener('scroll', () => {
            if (modal_win.scrollTop > 0) {
              button.classList.remove('tcp-button-disabled');
            }
          }, { passive: true, once: true});

          // Close modal window when button is clicked to continue.
          button.addEventListener('click', () => {
            Drupal.dialog(modal_win).close();
          });

        });
    }

  };
})(Drupal, once);
