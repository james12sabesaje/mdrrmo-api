<?php
declare(strict_types=1);

/**
* MDRRMO Emergency Reporting API
* POST /api/incidents/create.php
*
* Inserts an emergency report into public.emergency_incidents.
* Creates the required PostGIS geom value from longitude/latitude.
*/

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: https://mdrrmo-constituents-xc7j.hatchable.site');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
header('Access-Control-Max-Age: 86400');

function respond(int $status, array $data): never
{
   http_response_code($status);
   echo json_encode(
       $data,
       JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
   );
   exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
   http_response_code(204);
   exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
   header('Allow: POST, OPTIONS');
   respond(405, [
       'success' => false,
       'message' => 'Use POST to submit an emergency report.'
   ]);
}

// Reject requests without an idempotency key before validating or writing incident fields.
$requestId = trim((string)($_POST['request_id'] ?? ''));
if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $requestId)) {
   respond(422, ['success' => false, 'message' => 'A valid request identifier is required. Please reload the form and try again.']);
}

try {
   // db_connection.php is in the repository's src directory.
   require_once __DIR__ . '/../../../src/db_connection.php';

   if (!function_exists('getDatabaseConnection')) {
       throw new RuntimeException(
           'Database connection helper was not loaded.'
       );
   }

   // The existing frontend submits FormData.
   $emergencyType = trim((string)($_POST['emergency_type'] ?? ''));
   $description = trim((string)($_POST['description'] ?? ''));
   $personsRaw = $_POST['persons_affected'] ?? null;
   $latitudeRaw = $_POST['latitude'] ?? null;
   $longitudeRaw = $_POST['longitude'] ?? null;
   $accuracyRaw = $_POST['gps_accuracy'] ?? null;

   $allowedTypes = [
       'Flood',
       'Fire',
       'Landslide',
       'Road Accident',
       'Medical Emergency',
       'Storm/Typhoon',
       'Earthquake',
       'Other'
   ];

   if (!in_array($emergencyType, $allowedTypes, true)) {
       respond(422, [
           'success' => false,
           'message' => 'Please select a valid emergency type.'
       ]);
   }

   if ($description === '') {
       respond(422, [
           'success' => false,
           'message' => 'Please describe the emergency.'
       ]);
   }

   if (strlen($description) > 5000) {
       respond(422, [
           'success' => false,
           'message' => 'The description must not exceed 5000 characters.'
       ]);
   }

   if (
       $personsRaw === null ||
       filter_var($personsRaw, FILTER_VALIDATE_INT) === false ||
       (int)$personsRaw < 0
   ) {
       respond(422, [
           'success' => false,
           'message' => 'Enter a valid number of persons affected.'
       ]);
   }

   if (
       !is_numeric($latitudeRaw) ||
       !is_numeric($longitudeRaw)
   ) {
       respond(422, [
           'success' => false,
           'message' => 'Valid GPS latitude and longitude are required.'
       ]);
   }

   $latitude = (float)$latitudeRaw;
   $longitude = (float)$longitudeRaw;
   $personsAffected = (int)$personsRaw;

   if (
       $latitude < -90 || $latitude > 90 ||
       $longitude < -180 || $longitude > 180
   ) {
       respond(422, [
           'success' => false,
           'message' => 'GPS coordinates are outside the valid range.'
       ]);
   }

   $accuracy = null;

   if ($accuracyRaw !== null && $accuracyRaw !== '') {
       if (!is_numeric($accuracyRaw) || (float)$accuracyRaw < 0) {
           respond(422, [
               'success' => false,
               'message' => 'GPS accuracy must be a non-negative number.'
           ]);
       }

       $accuracy = (float)$accuracyRaw;
   }

   // The image bytes are stored in private object storage by the trusted
   // application backend. Render PostgreSQL stores only the stable photo route.
   $photoUrl = trim((string)($_POST['photo_url'] ?? ''));
   if ($photoUrl !== '' && !preg_match('#^/api/incident-photo\\?key=emergency-reports%2F[a-zA-Z0-9._-]+$#', $photoUrl)) {
       respond(422, ['success' => false, 'message' => 'The photo reference is invalid. Please choose the photo again.']);
   }

   /*
    * Backward-compatible multipart validation for any older clients.
    */
   if (isset($_FILES['photo']) &&
       $_FILES['photo']['error'] !== UPLOAD_ERR_NO_FILE) {

       if ($_FILES['photo']['error'] !== UPLOAD_ERR_OK) {
           respond(422, [
               'success' => false,
               'message' => 'The photo upload failed. Please try again.'
           ]);
       }

       if ((int)$_FILES['photo']['size'] > 5 * 1024 * 1024) {
           respond(422, [
               'success' => false,
               'message' => 'The photo must not exceed 5 MB.'
           ]);
       }

       $finfo = new finfo(FILEINFO_MIME_TYPE);
       $mime = $finfo->file($_FILES['photo']['tmp_name']);

       $allowedMimes = [
           'image/jpeg',
           'image/png',
           'image/webp',
           'image/gif'
       ];

       if (!in_array($mime, $allowedMimes, true)) {
           respond(422, [
               'success' => false,
               'message' => 'Upload a JPEG, PNG, WEBP, or GIF image.'
           ]);
       }
   }

   $pdo = getDatabaseConnection();

   // The browser keeps this UUID across safe retries. Store it separately so
   // repeated requests return the same committed incident instead of inserting twice.
   $pdo->exec("
       CREATE TABLE IF NOT EXISTS public.emergency_submission_requests (
           request_id UUID PRIMARY KEY,
           incident_id BIGINT NOT NULL REFERENCES public.emergency_incidents(incident_id),
           created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
       )
   ");

   // Additive migration: existing incident records are preserved.
   $pdo->exec("ALTER TABLE public.emergency_incidents ADD COLUMN IF NOT EXISTS photo_url TEXT");

   try {
       $pdo->beginTransaction();

       // Serialize concurrent retries for the same UUID before checking/inserting.
       $lock = $pdo->prepare("SELECT pg_advisory_xact_lock(hashtext(:request_id))");
       $lock->execute([':request_id' => $requestId]);

       $existing = $pdo->prepare("
           SELECT i.incident_id, i.reported_at
           FROM public.emergency_submission_requests r
           JOIN public.emergency_incidents i ON i.incident_id = r.incident_id
           WHERE r.request_id = :request_id
           FOR UPDATE OF r
       ");
       $existing->execute([':request_id' => $requestId]);
       $prior = $existing->fetch(PDO::FETCH_ASSOC);

       if ($prior) {
           if ($photoUrl !== '') {
               $photoUpdate = $pdo->prepare("UPDATE public.emergency_incidents SET photo_url = :photo_url, updated_at = CURRENT_TIMESTAMP WHERE incident_id = :incident_id");
               $photoUpdate->execute([':photo_url' => $photoUrl, ':incident_id' => (int)$prior['incident_id']]);
           }
           $pdo->commit();
           respond(200, [
               'success' => true,
               'duplicate' => true,
               'persistence_status' => 'committed',
               'message' => 'This emergency report was already saved.',
               'incident_id' => (int)$prior['incident_id'],
               'reported_at' => $prior['reported_at']
           ]);
       }

       $sql = "
           INSERT INTO public.emergency_incidents (
               emergency_type, latitude, longitude, gps_accuracy, geom,
               description, persons_affected, status, reported_at, updated_at, photo_url
           )
           VALUES (
               :emergency_type, :latitude, :longitude, :gps_accuracy,
               ST_SetSRID(ST_MakePoint(:geom_longitude, :geom_latitude), 4326),
               :description, :persons_affected, 'submitted',
               CURRENT_TIMESTAMP, CURRENT_TIMESTAMP, :photo_url
           )
           RETURNING incident_id, reported_at, photo_url
       ";

       $stmt = $pdo->prepare($sql);
       $stmt->execute([
           ':emergency_type' => $emergencyType,
           ':latitude' => $latitude,
           ':longitude' => $longitude,
           ':gps_accuracy' => $accuracy,
           ':geom_longitude' => $longitude,
           ':geom_latitude' => $latitude,
           ':description' => $description,
           ':persons_affected' => $personsAffected,
           ':photo_url' => ($photoUrl !== '' ? $photoUrl : null)
       ]);

       $incident = $stmt->fetch(PDO::FETCH_ASSOC);
       if (!$incident) {
           throw new RuntimeException('PostgreSQL did not return the inserted incident.');
       }

       $link = $pdo->prepare("
           INSERT INTO public.emergency_submission_requests (request_id, incident_id)
           VALUES (:request_id, :incident_id)
       ");
       $link->execute([
           ':request_id' => $requestId,
           ':incident_id' => (int)$incident['incident_id']
       ]);

       $pdo->commit();

       respond(201, [
           'success' => true,
           'duplicate' => false,
           'persistence_status' => 'committed',
           'message' => 'Emergency report submitted successfully.',
           'incident_id' => (int)$incident['incident_id'],
           'reported_at' => $incident['reported_at']
       ]);
   } catch (Throwable $writeError) {
       if ($pdo->inTransaction()) {
           $pdo->rollBack();
       }
       throw $writeError;
   }

} catch (Throwable $e) {
   // Keep detailed errors in Render logs, not in the public response.
   error_log(
       'MDRRMO create incident API error: ' .
       get_class($e) . ': ' . $e->getMessage()
   );

   respond(500, [
       'success' => false,
       'message' => 'Unable to save the emergency report. Check the Render server logs.'
   ]);
}


