/**
 * @file
 * Manage phenotypes importer launchpad events.
 */

(function (Drupal, once) {

  Drupal.behaviors.importerLaunchpad = {
    attach(context, settings) {

      // The button in the modal window that activates after compliance check.
      once('enable-button-on-scroll', '#tcp-upload-ready-button', context)
        .forEach((button) => {

          const modal_win = button.closest('#tcp-modal-window');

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

      const containerClass = '.tcp-metadata_field_container';

      // Research experiment autocomplete field events.
      const fieldProject = containerClass + ' input[type="text"]';

      once('prevent-submit', fieldProject, context)
        .forEach((textField) => {

          // On enter key.
          textField.addEventListener('keydown', (event) => {
            if (event.key == 'Enter') {
              event.preventDefault();
            }
          });
        });
    }

  };
})(Drupal, once);
