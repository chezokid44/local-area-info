<?php
// Stands in for postcodes.io in the tests, so they don't need the internet.
$places = ['WS6 7AA' => [52.6600, -2.0300], 'WS11 1AA' => [52.6900, -2.0300], 'B1 1AA' => [52.4800, -1.9000], 'WS6 6AA' => [52.6640, -2.0100]];
$postcode = rawurldecode(basename($_SERVER['REQUEST_URI']));
header('Content-Type: application/json');
if ($postcode === 'WS9 9ZZ') {
    http_response_code(500);
    exit('broken');
}
if (!isset($places[$postcode])) {
    http_response_code(404);
    exit('{"status":404,"error":"Postcode not found"}');
}
echo json_encode(['status' => 200, 'result' => ['postcode' => $postcode, 'latitude' => $places[$postcode][0], 'longitude' => $places[$postcode][1]]]);
