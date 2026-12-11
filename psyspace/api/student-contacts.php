<?php
declare(strict_types=1);

/*
 * Student contact storage has been retired from the psychological cabinet.
 * Contact details are maintained by the school office and must not be
 * collected or exposed through this application.
 */
http_response_code(410);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
echo json_encode([
    'ok' => false,
    'error' => 'contact_data_feature_disabled',
    'message' => 'Хранение контактных данных учащихся в психологическом кабинете отключено.'
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
exit;
