<?php
/* Job applications: emails the application (and resume, if attached) to the jobs inbox.
   Replaces Netlify Forms. The website posts the same fields it used to send to Netlify. */
declare(strict_types=1);
require __DIR__ . '/_lib.php';

const PH_JOB_STORES = ['wardsville' => 'Wardsville', 'stmartins' => 'St. Martins', 'westphalia' => 'Westphalia', 'jeffcity' => 'Jefferson City'];
const PH_RESUME_TYPES = ['pdf' => 'application/pdf', 'doc' => 'application/msword',
  'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
  'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'heic' => 'image/heic'];

try {
  if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') ph_json(['error' => 'Method not allowed.'], 405);
  ph_same_origin();
  if (!empty($_POST['bot-field'])) ph_json(['ok' => true]);

  $storeId = preg_replace('/^application-/', '', (string)($_POST['form-name'] ?? ''));
  if (!isset(PH_JOB_STORES[$storeId])) ph_json(['error' => 'Please pick the store you want to work at.'], 422);
  $f = fn($k, $max = 200) => ph_one_line($_POST[$k] ?? '', $max);
  $name = $f('name', 80); $email = $f('email', 254); $phone = $f('phone', 30);
  if (mb_strlen($name) < 2 || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen(preg_replace('/\D/', '', $phone)) < 10)
    ph_json(['error' => 'Please fill in your name, phone and email.'], 422);
  if (!ph_rate_ok('apply', 5, 3600)) ph_json(['error' => 'Too many applications from this connection. Please try again later.'], 429);

  $attach = [];
  if (!empty($_FILES['resume']) && ($_FILES['resume']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
    $up = $_FILES['resume'];
    $ext = strtolower(pathinfo((string)$up['name'], PATHINFO_EXTENSION));
    if ($up['error'] !== UPLOAD_ERR_OK || $up['size'] > 8 * 1024 * 1024) ph_json(['error' => 'That resume file is too big. Please keep it under 8 MB.'], 422);
    if (!isset(PH_RESUME_TYPES[$ext])) ph_json(['error' => 'Resume must be a PDF, Word file or photo.'], 422);
    if (!is_uploaded_file((string)$up['tmp_name'])) ph_json(['error' => 'Sorry, that resume didn\'t upload. Please try again.'], 422);
    /* check what the file really is, not just its name */
    if (class_exists('finfo')) {
      $real = (string)(new finfo(FILEINFO_MIME_TYPE))->file((string)$up['tmp_name']);
      $okTypes = ['pdf' => ['application/pdf'], 'doc' => ['application/msword', 'application/vnd.ms-office', 'application/CDFV2', 'application/x-ole-storage'],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip', 'application/octet-stream'],
        'jpg' => ['image/jpeg'], 'jpeg' => ['image/jpeg'], 'png' => ['image/png'], 'heic' => ['image/heic', 'image/heif', 'application/octet-stream']];
      if (!in_array($real, $okTypes[$ext], true)) ph_json(['error' => 'Resume must be a PDF, Word file or photo.'], 422);
    }
    $attach[] = ['name' => 'Resume - ' . preg_replace('/[^A-Za-z0-9 ]/', '', $name) . '.' . $ext, 'type' => PH_RESUME_TYPES[$ext],
                 'data' => (string)file_get_contents($up['tmp_name'])];
  }

  $store = PH_JOB_STORES[$storeId];
  $text = "New job application: Pizza Haus $store\n\n"
    . "Name: $name\nPhone: $phone\nEmail: $email\n16 or older: " . $f('age16', 10) . "\n"
    . "Position(s): " . $f('positions', 300) . "\n"
    . "Days: " . $f('days', 100) . "\nShifts: " . $f('shifts', 100) . "\n"
    . "Hours wanted: " . $f('hours', 30) . "\nEarliest start: " . $f('start', 20) . "\n\n"
    . "Experience:\n" . ph_clean($_POST['experience'] ?? '', 2000) . "\n\n"
    . "Anything else:\n" . ph_clean($_POST['notes'] ?? '', 1000) . "\n\n"
    . ($attach ? "Resume attached.\n" : "No resume attached.\n")
    . "Reply to this email to reach the applicant.\n";

  $ok = ph_mail((string)ph_config()['jobs_email'], "New job application: Pizza Haus $store ($name)", $text, $email, $attach);
  if (!$ok) ph_json(['error' => 'Sorry, that didn\'t go through.'], 502);
  ph_json(['ok' => true]);
} catch (Throwable $e) {
  error_log('[apply] ' . $e->getMessage());
  ph_json(['error' => 'Sorry, that didn\'t go through.'], 500);
}
