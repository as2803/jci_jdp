<?php

function integration_json(int $status, array $body): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function setu_api_request(array $config, string $path, array $payload): array
{
    $setu = $config['setu'] ?? [];
    $base = rtrim((string)($setu['base_url'] ?? ''), '/');
    $host = strtolower((string)parse_url($base, PHP_URL_HOST));
    if (!in_array($host, ['dg.setu.co', 'dg-sandbox.setu.co'], true)
        || empty($setu['client_id']) || empty($setu['client_secret']) || empty($setu['product_instance_id'])) {
        throw new RuntimeException('Setu credentials are not configured. Add the Setu sandbox or production credentials to config.php.');
    }
    if (!function_exists('curl_init')) throw new RuntimeException('PHP cURL is required for Setu verification.');
    $curl = curl_init($base.$path);
    curl_setopt_array($curl, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_SLASHES),
        CURLOPT_HTTPHEADER => [
            'Accept: application/json', 'Content-Type: application/json',
            'x-client-id: '.$setu['client_id'], 'x-client-secret: '.$setu['client_secret'],
            'x-product-instance-id: '.$setu['product_instance_id'],
        ],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT => 25,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ]);
    $raw = curl_exec($curl);
    $http = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
    $error = curl_error($curl);
    curl_close($curl);
    if (!is_string($raw) || $raw === '') throw new RuntimeException($error !== '' ? 'Setu could not be reached. Check the server connection.' : 'Setu returned an empty response.');
    $data = json_decode($raw, true);
    if (!is_array($data)) throw new RuntimeException('Setu returned an unreadable response.');
    if ($http < 200 || $http >= 300) throw new RuntimeException('Setu verification failed. Check credentials, access, GSTIN or IFSC and try again.');
    return $data;
}

function handle_vendor_integrations(PDO $pdo, array $config, string $path, string $method): void
{
    if ($path !== 'vendor-bank-verify') return;
    if ($method !== 'POST') integration_json(405, ['success'=>false, 'message'=>'Use POST for verification requests.']);
    auth();
    if (!in_array(user()['role_code'] ?? '', ['ADMIN','HO_MANAGER','RO_MANAGER','DPC_OFFICER'], true)) {
        integration_json(403, ['success'=>false, 'message'=>'Your role cannot verify vendor details.']);
    }
    if (!hash_equals(csrf(), (string)($_POST['_csrf'] ?? ''))) {
        integration_json(419, ['success'=>false, 'message'=>'Session expired. Reload the vendor form and try again.']);
    }
    $vendorId = max(0, (int)($_POST['vendor_id'] ?? 0));
    require_access('vendors', $vendorId > 0 ? 'edit' : 'create');
    try {
        if ($vendorId < 1) integration_json(422, ['success'=>false, 'message'=>'Save the vendor first, then verify its bank account.']);
        if (($_POST['confirm_penny_drop'] ?? '') !== 'yes') integration_json(422, ['success'=>false, 'message'=>'Confirm the account verification before continuing.']);
        $lookup = $pdo->prepare('SELECT name,bank_account,ifsc,office_id FROM vendors WHERE id=?');
        $lookup->execute([$vendorId]);
        $vendor = $lookup->fetch();
        if (!$vendor || !party_is_visible($pdo,$vendor,true)) integration_json(404, ['success'=>false, 'message'=>'Vendor not found in your scope.']);
        $accountNumber = preg_replace('/\s+/', '', (string)$vendor['bank_account']) ?? '';
        $ifsc = strtoupper(trim((string)$vendor['ifsc']));
        if (!preg_match('/^[0-9]{9,18}$/', $accountNumber) || !preg_match('/^[A-Z]{4}0[A-Z0-9]{6}$/', $ifsc)) {
            integration_json(422, ['success'=>false, 'message'=>'Save a valid 9–18 digit account number and IFSC before verification.']);
        }
        $response = setu_api_request($config, '/api/verify/ban', ['ifsc'=>$ifsc, 'accountNumber'=>$accountNumber]);
        $verified = strtolower((string)($response['verification'] ?? '')) === 'success' && !empty($response['data']['name']);
        $status = $verified ? 'verified' : 'failed';
        $holder = $verified ? mb_substr(trim((string)$response['data']['name']), 0, 180) : null;
        $reference = mb_substr(trim((string)($response['data']['transactionReference'] ?? $response['id'] ?? '')), 0, 80);
        $update=$pdo->prepare("UPDATE vendors SET bank_verification_status=?,bank_verified_name=?,bank_verification_reference=?,
                              bank_verified_at=IF(?='verified',NOW(),NULL) WHERE id=? AND bank_account=? AND ifsc=? AND office_id<=>?");
        $update->execute([$status,$holder,$reference,$status,$vendorId,$vendor['bank_account'],$vendor['ifsc'],$vendor['office_id']]);
        if (!$update->rowCount()) {
            $lookup->execute([$vendorId]);
            $current=$lookup->fetch();
            if (!$current || $current['bank_account']!==$vendor['bank_account'] || $current['ifsc']!==$vendor['ifsc'] || !party_is_visible($pdo,$current,true)) {
                integration_json(409,['success'=>false,'message'=>'The saved vendor details changed during verification. Reload the vendor and try again.']);
            }
        }
        audit($pdo, 'vendor_bank_verify', 'vendor', $vendorId, ['status'=>$status,'reference'=>$reference]);
        integration_json(200, [
            'success'=>$verified, 'verified'=>$verified, 'status'=>$status, 'name'=>$holder,
            'reference'=>$reference, 'message'=>$verified ? 'Bank account verified. Compare the returned holder name with the vendor record.' : 'Bank account verification failed or returned no holder name.',
        ]);
    } catch (Throwable $error) {
        error_log('Vendor verification error: '.$error->getMessage());
        integration_json(502, ['success'=>false, 'message'=>$error->getMessage()]);
    }
}

handle_vendor_integrations($pdo, $config, $path, $method);
