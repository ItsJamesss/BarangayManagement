<?php
/**
 * DocuNest - GIS helpers
 */
require_once __DIR__ . '/functions.php';

/**
 * Default map view: saved in settings ("Save view as default" on the GIS page), else the
 * Mahayahay Barangay Hall (Google Maps plus code 4C52+5CG, Lingig): 8.1079398 N, 126.4010750 E.
 * OpenStreetMap's point for the barangay (8.1084, 126.4018) agrees to about 60 m. PhilAtlas's
 * reference point (8.0910, 126.3892) is about 2.3 km south-west, and the original default
 * (8.0406, 126.4120) was near the Lingig poblacion, about 7.5 km south.
 */
function gisCenter(): array {
    return [
        'lat'  => (float)(getSetting('map_center_lat') ?: 8.1079398),
        'lng'  => (float)(getSetting('map_center_lng') ?: 126.4010750),
        'zoom' => (int)(getSetting('map_zoom') ?: 15),
    ];
}
