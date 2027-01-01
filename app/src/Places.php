<?php
declare(strict_types=1);

namespace App;

/** The villages, the towns around them, and how far away a postcode is. */
final class Places
{
    public const VILLAGES = ['both' => 'Both villages', 'cheslyn_hay' => 'Cheslyn Hay', 'great_wyrley' => 'Great Wyrley'];

    /** Midway between the centres of the two villages. Distances are measured from here. */
    public const CENTRE = [52.6606, -2.0244];

    /**
     * Towns and villages a business can choose: those within 10 miles, plus a few whose edges are.
     * The postcode decides whether the business itself is close enough.
     */
    public const TOWNS = ['Cheslyn Hay', 'Great Wyrley', 'Acton Trussell', 'Aldridge', 'Armitage', 'Bilbrook', 'Bilston', 'Bloxwich', 'Brewood',
        'Bridgtown', 'Brownhills', 'Burntwood', 'Cannock', 'Chasetown', 'Codsall', 'Coseley', 'Coven', 'Darlaston', 'Dudley',
        'Essington', 'Featherstone', 'Great Barr', 'Great Haywood', 'Hammerwich', 'Heath Hayes', 'Hednesford', 'Huntington',
        'Landywood', 'Lichfield', 'Little Aston', 'Norton Canes', 'Pelsall', 'Penkridge', 'Perton', 'Rugeley', 'Rushall',
        'Sedgley', 'Shareshill', 'Shenstone', 'Stafford', 'Streetly', 'Sutton Coldfield', 'Tettenhall', 'Tipton', 'Walsall',
        'Walsall Wood', 'Wednesbury', 'Wednesfield', 'West Bromwich', 'Wheaton Aston', 'Willenhall', 'Wolverhampton'];

    public static function village(string $value): string
    {
        return isset(self::VILLAGES[$value]) ? $value : throw new ApiError(422, 'Choose a village.', 'village');
    }

    /** Put a postcode in its usual form (WS6 7AA), or throw. */
    public static function postcode(string $text): string
    {
        $text = strtoupper(preg_replace('/\s+/', '', $text));
        if (!preg_match('/^([A-Z]{1,2}\d[A-Z\d]?)(\d[A-Z]{2})$/', $text, $m)) {
            throw new ApiError(422, 'Enter a full postcode, such as WS6 7AA.', 'postcode');
        }
        return "$m[1] $m[2]";
    }

    /** Miles in a straight line from the villages to this postcode. */
    public static function miles(string $postcode): float
    {
        $at = Db::row('SELECT latitude, longitude FROM postcodes WHERE postcode = ?', [$postcode]);
        if (!$at) {
            $at = self::lookUp($postcode);
            Db::run('INSERT IGNORE INTO postcodes (postcode, latitude, longitude) VALUES (?, ?, ?)', [$postcode, $at['latitude'], $at['longitude']]);
        }
        return self::distance(self::CENTRE, [(float) $at['latitude'], (float) $at['longitude']]);
    }

    /** Throw if postcodes can't be looked up at the moment. */
    public static function test(): void
    {
        self::lookUp('WS6 7AA');
    }

    /** Ask postcodes.io, a free service using open Ordnance Survey and ONS data. Only the postcode is sent. */
    private static function lookUp(string $postcode): array
    {
        $base = config('postcode_api') ?: 'https://api.postcodes.io';
        $ch = curl_init("$base/postcodes/" . rawurlencode($postcode));
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8, CURLOPT_CONNECTTIMEOUT => 4]);
        $body = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $found = is_string($body) ? (json_decode($body, true)['result'] ?? null) : null;
        if ($status === 404) {
            throw new ApiError(422, 'We can\'t find that postcode. Please check it.', 'postcode');
        }
        if ($status !== 200 || !isset($found['latitude'], $found['longitude'])) {
            error_log("Postcode lookup failed with status $status: " . curl_error($ch));
            throw new ApiError(503, 'We can\'t check postcodes just now. Please try again in a few minutes.', 'postcode');
        }
        return $found;
    }

    public static function distance(array $a, array $b): float
    {
        [$lat1, $lon1, $lat2, $lon2] = array_map('deg2rad', [...$a, ...$b]);
        $h = sin(($lat2 - $lat1) / 2) ** 2 + cos($lat1) * cos($lat2) * sin(($lon2 - $lon1) / 2) ** 2;
        return 2 * 3958.8 * asin(sqrt($h));
    }
}
