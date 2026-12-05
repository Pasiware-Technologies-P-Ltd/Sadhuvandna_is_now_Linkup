<?php
header('Content-Type: application/json; charset=UTF-8');
header('Access-Control-Allow-Origin: *');

echo json_encode([
    'status' => 'success',
    'service' => 'Linkup API',
    'message' => 'API server is running normally.',
    'timestamp' => date('c')
]);
