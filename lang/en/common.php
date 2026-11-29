<?php
/*
 * English — shared texts. Same keys as lang/fr/common.php (reference). Keep placeholders {name}.
 */
return [
    '_name' => 'English',

    // --- context window ("purge the model?" modal)
    'ctx_purge.title'  => 'Model window too small',
    'ctx_purge.hint'   => 'The model picks up the new window the next time it loads. Without purging, it keeps the old value until it is unloaded.',
    'ctx_purge.purge'  => 'Purge the model',
    'ctx_purge.later'  => 'Later',

    // --- general
    'app.default_title'   => 'Personas',
    'common.close'        => 'Close',
    'lightbox.label' => 'Photo viewer',
    'lightbox.download' => 'Download the photo',
    'lightbox.prev' => 'Previous photo',
    'lightbox.next' => 'Next photo',
    'notfound.title'      => 'Not found',
    'notfound.text'       => 'This page doesn’t exist (anymore).',
    'notfound.back'       => 'Back to the library',

    // --- navigation
    'nav.main'            => 'Main navigation',
    'nav.mobile'          => 'Mobile navigation',
    'nav.library'         => 'Library',
    'nav.chats'           => 'Chats',
    'nav.favorites'       => 'Favorites',
    'nav.archives'        => 'Archive',
    'nav.new'             => 'New',
    'nav.new_persona'     => 'New persona',
    'nav.settings'        => 'Settings',
    'nav.logout'          => 'Log out',
    'logout.title'        => 'Log out',
    'logout.confirm'      => 'Log out of PersonaVault?',

    // --- login
    'login.title'         => 'Log in',
    'login.tagline'       => 'Your library of personas, photos and prompts.',
    'login.no_password'   => 'No password configured: copy {example} to {local} and fill in your hash.',
    'login.password'      => 'Password',
    'login.submit'        => 'Enter',
    'login.wrong'         => 'Wrong password.',
    'login.blocked'       => 'Too many attempts. Try again in {n} min.',
    'login.now_blocked'   => 'Too many attempts: try again in {n} min.',

    // --- settings: language
    'settings.lang.label' => 'Interface language',
    'settings.lang.auto'  => 'Automatic (browser language)',
    'settings.look.saved' => 'Appearance saved.',

    // --- JavaScript: modal dialogs
    'js.modal.close'          => 'Close',
    'js.modal.ok'             => 'OK',
    'js.modal.info'           => 'Information',
    'js.modal.confirm_title'  => 'Confirm',
    'js.modal.confirm'        => 'Confirm',
    'js.modal.cancel'         => 'Cancel',
    'js.modal.got_it'         => 'Got it',
    'js.modal.delete_title'   => 'Delete?',
    'js.modal.delete'         => 'Delete',
    'js.unsaved.title'        => 'Unsaved changes',
    'js.unsaved.text'         => 'You changed some settings without saving them. Leaving now discards them.',
    'js.unsaved.stay'         => 'Stay on this page',
    'js.unsaved.leave'        => 'Leave without saving',
    'js.chat.jump'            => 'Jump to the latest message',
    'js.unsaved.revert' => 'Undo',
    'js.unsaved.revert_title' => 'Undo changes: back to the saved values',
    'js.unsaved.reverted' => 'Changes undone.',
];
