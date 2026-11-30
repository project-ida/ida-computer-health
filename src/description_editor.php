<?php
declare(strict_types=1);

// Require a same-origin JSON request with a custom header. Cross-origin forms
// cannot supply it, and the application does not allow CORS preflights.
function description_request_allowed(array $server): bool {
    if (($server['REQUEST_METHOD'] ?? '') !== 'POST' ||
        ($server['HTTP_X_IDA_HEALTH_EDIT'] ?? '') !== '1' ||
        strtolower(trim(explode(';', $server['CONTENT_TYPE'] ?? '')[0])) !== 'application/json') {
        return false;
    }
    $scheme = in_array(strtolower($server['HTTPS'] ?? ''), ['on', '1'], true) ? 'https' : 'http';
    $host = strtolower($server['HTTP_HOST'] ?? '');
    if (!preg_match('/^(?:[a-z0-9.-]+|\[[0-9a-f:]+\])(?::[0-9]+)?$/D', $host)) return false;
    $defaultPort = $scheme === 'https' ? ':443' : ':80';
    if (str_ends_with($host, $defaultPort)) $host = substr($host, 0, -strlen($defaultPort));
    return ($server['HTTP_ORIGIN'] ?? '') === $scheme . '://' . $host;
}

function description_input(string $body): array {
    if (strlen($body) > 16384) throw new InvalidArgumentException('Request too large.');
    $data = json_decode($body, true, 16, JSON_THROW_ON_ERROR);
    if (!is_array($data)) throw new InvalidArgumentException('Invalid description request.');
    $name = $data['computer_name'] ?? null;
    $description = $data['description'] ?? null;
    $previous = $data['previous_description'] ?? null;
    if (!is_string($name) || trim($name) === '' || strlen($name) > 256 || str_contains($name, "\0") ||
        !is_string($description) || !is_string($previous) || str_contains($previous, "\0")) {
        throw new InvalidArgumentException('Invalid computer name or description.');
    }
    $description = trim($description);
    if (!preg_match('/^.{0,250}$/usD', $description) || preg_match('/[\x00-\x1f\x7f]/', $description)) {
        throw new InvalidArgumentException('Use a single-line description of at most 250 characters.');
    }
    return [$name, $description, $previous];
}

// Only known computers may be edited. An existing health record or an explicit
// dashboard selection can register a computer that is not yet in the registry.
// The conflict clause touches only description, and detects concurrent edits.
function save_description(PDO $db, string $name, string $description, string $previous, array $selected): ?string {
    if ($selected !== [] && !in_array($name, $selected, true)) return null;
    $sql = <<<'SQL'
WITH input AS (
    SELECT CAST(:computer AS text) AS computer_name,
           CAST(:description AS text) AS description,
           CAST(:configured AS integer) AS configured
)
INSERT INTO public.computers AS target (computer_name, description)
SELECT computer_name, description FROM input
WHERE configured = 1
   OR EXISTS (SELECT 1 FROM public.computers c WHERE c.computer_name = input.computer_name)
   OR EXISTS (SELECT 1 FROM public.computer_health h WHERE h.computer_name = input.computer_name)
ON CONFLICT (computer_name) DO UPDATE SET description = EXCLUDED.description
WHERE COALESCE(target.description, '') = :previous
RETURNING description
SQL;
    $stmt = $db->prepare($sql);
    $stmt->execute(['computer' => $name, 'description' => $description, 'previous' => $previous,
        'configured' => in_array($name, $selected, true) ? 1 : 0]);
    $saved = $stmt->fetchColumn();
    return $saved === false ? null : (string)$saved;
}

function handle_description_save(bool $demo): void {
    header('Content-Type: application/json; charset=utf-8');
    if (!description_request_allowed($_SERVER)) {
        http_response_code(403); echo json_encode(['error' => 'Same-origin JSON request required.']); return;
    }
    if ($demo) {
        http_response_code(403); echo json_encode(['error' => 'Description editing is unavailable in demo mode.']); return;
    }
    try {
        $body = file_get_contents('php://input', false, null, 0, 16385);
        if ($body === false) throw new InvalidArgumentException('Could not read request.');
        [$name, $description, $previous] = description_input($body);
    } catch (JsonException | InvalidArgumentException $error) {
        http_response_code(400);
        echo json_encode(['error' => $error instanceof InvalidArgumentException ? $error->getMessage() : 'Invalid JSON request.']);
        return;
    }
    $db = null;
    try {
        $config = settings();
        $db = database($config, false);
        $saved = save_description($db, $name, $description, $previous, $config['computers']);
        if ($saved === null) {
            $db->rollBack();
            http_response_code(409);
            echo json_encode(['error' => 'Computer unavailable or description changed. Cancel and refresh before editing again.']);
            return;
        }
        // Read the current local override but never modify it.
        [$overrides] = read_description_overrides(dirname(__DIR__) . '/computer_descriptions.json');
        $row = add_descriptions([['computer_name' => $name, 'description' => $saved]], $overrides)[0];
        $db->commit();
        echo json_encode($row, JSON_THROW_ON_ERROR);
    } catch (Throwable $error) {
        if ($db && $db->inTransaction()) $db->rollBack();
        error_log('Computer description save failed: ' . get_class($error));
        http_response_code(503);
        echo json_encode(['error' => 'Could not save description. Check database connectivity and write access to the computers table.']);
    }
}
