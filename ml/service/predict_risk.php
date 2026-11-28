<?php
/**
 * Calls the Flask prediction service (predict_api.py) and returns its answer.
 *
 * Usage:
 *   require_once 'predict_risk.php';
 *   $result = predict_risk([
 *       'midterm_score' => 62, 'assignment_avg' => 70, 'quiz_avg' => 65,
 *       'participation_score' => 55, 'projects_score' => 68,
 *   ]);
 *   if ($result['ok']) { echo $result['risk']; } else { echo $result['error']; }
 *
 * Returns an array:
 *   ['ok' => true,  'risk' => 'High', 'probabilities' => ['High' => 0.617, ...]]
 *   ['ok' => false, 'error' => 'message to show the lecturer']
 */

const PREDICT_URL = 'http://127.0.0.1:5000/predict';
const PREDICT_FIELDS = ['midterm_score', 'assignment_avg', 'quiz_avg', 'participation_score', 'projects_score'];

function predict_risk(array $marks): array
{
    // Check the marks here too, so a bad form entry gets a clear message
    // without a round trip. Flask checks them again on its side.
    $payload = [];
    foreach (PREDICT_FIELDS as $field) {
        if (!isset($marks[$field]) || !is_numeric($marks[$field])) {
            return ['ok' => false, 'error' => "Missing or non-numeric value for $field."];
        }
        $value = (float) $marks[$field];
        if ($value < 0 || $value > 100) {
            return ['ok' => false, 'error' => "$field must be between 0 and 100."];
        }
        $payload[$field] = $value;
    }

    $ch = curl_init(PREDICT_URL);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
        CURLOPT_POSTFIELDS     => json_encode($payload),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 2,
        CURLOPT_TIMEOUT        => 5,
    ]);
    $body   = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curl_error = curl_error($ch);
    curl_close($ch);

    if ($body === false) {
        // Usually means predict_api.py is not running.
        return ['ok' => false, 'error' => 'Prediction service unavailable. Is predict_api.py running? (' . $curl_error . ')'];
    }

    $data = json_decode($body, true);
    if (!is_array($data)) {
        return ['ok' => false, 'error' => 'Prediction service sent an unreadable reply.'];
    }
    if ($status !== 200) {
        return ['ok' => false, 'error' => $data['error'] ?? "Prediction service error (HTTP $status)."];
    }

    return [
        'ok'            => true,
        'risk'          => $data['risk'],
        'probabilities' => $data['probabilities'],
    ];
}
