/**
 * @file
 * Manage phenotypes importer launchpad events.
 */

(function (Drupal, once) {

  Drupal.behaviors.importerLaunchpad = {
    attach(context, settings) {

      // The button in the modal window that activates after compliance check.
      // @see src/form/PhenotypesImporterPreuploadCheckForm.php
      once('enable-button-on-scroll', '#tcp-upload-ready-button', context)
        .forEach((button) => {

          const modal_win = button.closest('#drupal-modal');

          // On scroll of column headers.
          modal_win.addEventListener('scroll', () => {
            if (modal_win.scrollTop > 0) {
              button.classList.remove('tcp-button-disabled');
            }
          }, { passive: true, once: true});

          // On click of the button, close the modal window.
          button.addEventListener('click', () => {
            Drupal.dialog(modal_win).close();
          });

        });
    }

  };
})(Drupal, once);
