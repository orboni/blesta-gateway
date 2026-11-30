<?php

// Records Orboni payments whose webhook was lost or failed, and takes back
// those whose money left the chain. Blesta gives gateways no cron task, so
// add this one beside Blesta's own, every 15 minutes:
//
//     */15 * * * * php /path/to/blesta/components/gateways/nonmerchant/orboni/cron.php
//
// Blesta's folder can be given as an argument, for a gateway that is linked
// there from elsewhere. MIT, see LICENSE.

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = rtrim($argv[1] ?? dirname(__DIR__, 4), '/');
if (! is_file($root.'/lib/init.php') || ! is_dir($root.'/components/gateways')) {
    fwrite(STDERR, "No Blesta in {$root}. Give its folder as an argument.\n");
    exit(1);
}

$failed = false;

try {
    chdir($root);
    // Blesta takes its web folder from these, as for "php index.php cron".
    $_SERVER['SCRIPT_NAME'] = $_SERVER['PHP_SELF'] = $root.'/index.php';
    require $root.'/lib/init.php';

    $models = new stdClass;
    Loader::loadModels($models, ['Companies', 'GatewayManager']);
    $installed = (new Record)->query("SELECT company_id FROM gateways WHERE class = 'orboni' AND type = 'nonmerchant' ORDER BY id")->fetchAll();

    foreach ($installed as $row) {
        $companyId = (int) $row->company_id;

        try {
            $timezone = $models->Companies->getSetting($companyId, 'timezone');
            Configure::set('Blesta.company', $models->Companies->get($companyId));
            Configure::set('Blesta.company_id', $companyId);
            Configure::set('Blesta.company_timezone', $timezone->value ?? 'UTC');

            $gateway = $models->GatewayManager->getInstalledNonmerchant($companyId, 'orboni');
            $meta = [];
            foreach ($gateway->meta as $field) {
                $meta[$field->key] = $field->value;
            }
            $components = new stdClass;
            Loader::loadComponents($components, ['Gateways']);
            $orboni = $components->Gateways->create('orboni', 'nonmerchant');
            $orboni->setMeta($meta);
            $orboni->setGatewayId($gateway->id);

            $sessions = $orboni->unrecorded();
        } catch (Throwable $e) {
            // Orboni is away, or the key is not set yet.
            fwrite(STDERR, "Company {$companyId}: {$e->getMessage()}\n");
            $failed = true;

            continue;
        }

        $kept = 0;
        foreach ($sessions as $sessionId) {
            $why = '';

            try {
                // As when its client comes back: Blesta records it the same way.
                $payment = new stdClass;
                Loader::loadComponents($payment, ['GatewayPayments']);
                $payment->GatewayPayments->processNotification('orboni', ['session_id' => $sessionId], []);
            } catch (Throwable $e) {
                $why = ': '.$e->getMessage();
            }
            if (Orboni::finish() && $why === '') {
                $kept++;
            } else {
                fwrite(STDERR, "Company {$companyId}: {$sessionId} could not be recorded{$why}\n");
                $failed = true;
            }
        }
        echo "Company {$companyId}: {$kept} payment(s) checked and up to date.\n";
    }
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage()."\n");
    exit(1);
}

exit($failed ? 1 : 0);
