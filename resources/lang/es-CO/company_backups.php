<?php

return [

    'export'            => 'Exportar / Copia de seguridad',
    'import'            => 'Importar copia de seguridad',
    'restoring'         => 'Restaurando…',
    'switch_to_company' => 'Cambiar a la empresa',

    'import_title'       => 'Restaurar desde una copia de seguridad de Libre Accounting',
    'import_description' => 'Sube un archivo de copia de seguridad (.zip) exportado desde Libre Accounting para recrear la empresa en esta instancia.',
    'import_action'      => 'Restaurar copia de seguridad',

    'messages' => [
        'export_started'    => 'La copia de seguridad ha comenzado. Se te notificará cuando la descarga esté lista.',
        'exporting'         => 'Creando la copia de seguridad de la empresa…',
        'export_completed'  => 'La copia de seguridad de la empresa está lista.',
        'import_started'    => 'La restauración ha comenzado. Esto puede tardar un rato en copias de seguridad grandes.',
        'importing'         => 'Restaurando la empresa…',
        'import_completed'  => 'La empresa se restauró correctamente.',
        'import_disabled'   => 'La empresa está deshabilitada por ahora: sus plantillas recurrentes no crean nada y no se envían recordatorios. Cuando la habilites, las plantillas continuarán a partir de ese día. Si la empresa original todavía está en uso, ambas crearán y enviarán las mismas facturas.',
        'failed'            => 'Algo salió mal.',
    ],

    'warnings' => [
        'title'                 => 'La restauración finalizó con algunas observaciones:',
        'disabled_modules'      => 'La copia de seguridad hace referencia a estos módulos, pero no están instalados aquí, por lo que quedaron deshabilitados: :modules.',
        'skipped_reports'       => 'Se omitieron :count informe(s) porque su tipo de informe no está instalado en esta instancia.',
        'unbundled_media'       => ':count archivo(s) estaban almacenados en un almacenamiento remoto y no se incluyeron; vuelve a subirlos manualmente.',
        'missing_currency_refs' => ':count registro(s) hacían referencia a una moneda que no estaba en la copia de seguridad y se usó la moneda predeterminada en su lugar.',
    ],

    'errors' => [
        'invalid_format' => 'El archivo subido no es una copia de seguridad de empresa de Libre Accounting válida.',
        'newer_version'  => 'Esta copia de seguridad se creó con una versión más reciente de Libre Accounting. Actualiza esta instancia antes de restaurar.',
    ],

];
