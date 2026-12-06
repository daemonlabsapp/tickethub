<?php

/** Admin → People & access → Import people from CSV. */
return [
    'label' => lang('Admin.import.label'),
    'icon'  => 'clip',
    'order' => 22,
    'data'  => static function ($request, $me): array {
        $show = (string) $request->getGet('show');

        return [
            'importStage'  => $me ? \App\Controllers\Admin\ImportController::current((int) $me['id']) : null,
            'importShow'   => in_array($show, ['create', 'update', 'skip', 'error'], true) ? $show : 'all',
            'importMailOn' => \App\Libraries\Mailer::configured(),
        ];
    },
];
