<?php
/*
 * Español — textos comunes. Mismas claves que lang/fr/common.php (referencia). Conservar los marcadores {name}.
 */
return [
    '_name' => 'Español',

    // --- ventana de contexto (modal «¿purgar el modelo?»)
    'ctx_purge.title'  => 'Ventana del modelo demasiado pequeña',
    'ctx_purge.hint'   => 'El modelo toma la nueva ventana la próxima vez que se cargue. Sin purgar, mantiene el valor anterior hasta descargarse.',
    'ctx_purge.purge'  => 'Purgar el modelo',
    'ctx_purge.later'  => 'Más tarde',

    // --- general
    'app.default_title'   => 'Personas',
    'common.close'        => 'Cerrar',
    'lightbox.label' => 'Visor de fotos',
    'lightbox.download' => 'Descargar la foto',
    'lightbox.prev' => 'Foto anterior',
    'lightbox.next' => 'Foto siguiente',
    'notfound.title'      => 'No encontrado',
    'notfound.text'       => 'Esta página no existe (o ya no existe).',
    'notfound.back'       => 'Volver a la biblioteca',

    // --- navegación
    'nav.main'            => 'Navegación principal',
    'nav.mobile'          => 'Navegación móvil',
    'nav.library'         => 'Biblioteca',
    'nav.chats'           => 'Conversaciones',
    'nav.favorites'       => 'Favoritos',
    'nav.archives'        => 'Archivo',
    'nav.new'             => 'Nuevo',
    'nav.new_persona'     => 'Nuevo persona',
    'nav.settings'        => 'Ajustes',
    'nav.logout'          => 'Cerrar sesión',
    'logout.title'        => 'Cerrar sesión',
    'logout.confirm'      => '¿Cerrar sesión en PersonaVault?',

    // --- inicio de sesión
    'login.title'         => 'Iniciar sesión',
    'login.tagline'       => 'Tu biblioteca de personas, fotos y prompts.',
    'login.no_password'   => 'No hay contraseña configurada: copia {example} como {local} e indica tu hash.',
    'login.password'      => 'Contraseña',
    'login.submit'        => 'Entrar',
    'login.wrong'         => 'Contraseña incorrecta.',
    'login.blocked'       => 'Demasiados intentos. Vuelve a intentarlo en {n} min.',
    'login.now_blocked'   => 'Demasiados intentos: vuelve a intentarlo en {n} min.',

    // --- ajustes: idioma
    'settings.lang.label' => 'Idioma de la interfaz',
    'settings.lang.auto'  => 'Automático (idioma del navegador)',
    'settings.look.saved' => 'Apariencia guardada.',

    // --- JavaScript: ventanas modales
    'js.modal.close'          => 'Cerrar',
    'js.modal.ok'             => 'OK',
    'js.modal.info'           => 'Información',
    'js.modal.confirm_title'  => 'Confirmar',
    'js.modal.confirm'        => 'Confirmar',
    'js.modal.cancel'         => 'Cancelar',
    'js.modal.got_it'         => 'Entendido',
    'js.modal.delete_title'   => '¿Eliminar?',
    'js.modal.delete'         => 'Eliminar',
    'js.unsaved.title'        => 'Cambios sin guardar',
    'js.unsaved.text'         => 'Has modificado ajustes sin guardarlos. Si sales ahora, se perderán.',
    'js.unsaved.stay'         => 'Quedarme en la página',
    'js.unsaved.leave'        => 'Salir sin guardar',
    'js.chat.jump'            => 'Ir al último mensaje',
    'js.unsaved.revert' => 'Deshacer',
    'js.unsaved.revert_title' => 'Deshacer los cambios: volver a los valores guardados',
    'js.unsaved.reverted' => 'Cambios deshechos.',
];
