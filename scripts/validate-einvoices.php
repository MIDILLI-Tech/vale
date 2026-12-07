<?php

declare(strict_types=1);

/**
 * Validates the generated XRechnung documents against the official KoSIT rules.
 *
 * Usage:
 *   php scripts/validate-einvoices.php --fetch   # download the validator once
 *   php scripts/validate-einvoices.php           # generate fixtures and validate
 *
 * The validator and its XRechnung configuration are pinned; bump the versions
 * below in a reviewed change rather than letting the rules drift silently.
 */

require __DIR__ . '/../vendor/autoload.php';

use ValeApp\Application\Shop\EInvoice\En16931Invoice;
use ValeApp\Infrastructure\EInvoice\UblInvoiceXmlBuilder;

const KOSIT_VALIDATOR_VERSION = '1.6.3';
const KOSIT_CONFIG_VERSION    = '2026-08-31';
const KOSIT_CONFIG_FILE       = 'xrechnung-3.0.2-validator-configuration-2026-08-31.zip';

$root   = dirname(__DIR__);
$work   = $root . '/storage/.kosit';
$jar    = $work . '/validator-' . KOSIT_VALIDATOR_VERSION . '-standalone.jar';
$config = $work;

$jarUrl    = 'https://github.com/itplr-kosit/validator/releases/download/v' . KOSIT_VALIDATOR_VERSION
    . '/validator-' . KOSIT_VALIDATOR_VERSION . '-standalone.jar';
$configUrl = 'https://github.com/itplr-kosit/validator-configuration-xrechnung/releases/download/v'
    . KOSIT_CONFIG_VERSION . '/' . KOSIT_CONFIG_FILE;

/**
 * Runs a command without a shell so paths survive on every platform.
 *
 * @param list<string> $args
 */
function run(array $args, ?string &$output = null): int
{
    // The validator probes stdin to detect piped input. A console-less caller
    // makes that probe throw on Windows, and a pipe makes it wait for more XML,
    // so stdin is an empty regular file: the probe sees zero bytes and the file
    // list we pass explicitly is what gets validated.
    $stdin = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'kosit-empty-stdin';
    if (!is_file($stdin)) {
        touch($stdin);
    }

    // Output goes to a file rather than pipes: the validator prints a full
    // report on stdout, and two pipes that size deadlock on Windows.
    $log = (string) tempnam(sys_get_temp_dir(), 'kosit-log');

    $descriptors = [0 => ['file', $stdin, 'r'], 1 => ['file', $log, 'w'], 2 => ['file', $log, 'a']];
    $process     = proc_open($args, $descriptors, $pipes);

    if (!is_resource($process)) {
        $output = 'Could not start: ' . implode(' ', $args);
        @unlink($log);

        return 1;
    }

    $status = proc_close($process);
    $output = trim((string) file_get_contents($log));
    @unlink($log);

    return $status;
}

if (in_array('--fetch', $argv, true)) {
    if (!is_dir($work)) {
        mkdir($work, 0775, true);
    }

    if (!is_file($jar) && run(['curl', '-fsSL', '-o', $jar, $jarUrl], $log) !== 0) {
        fwrite(STDERR, "Could not download the KoSIT validator:\n{$log}\n");
        exit(1);
    }

    if (!is_file($work . '/scenarios.xml')) {
        $zip = $work . '/xrechnung.zip';
        if (run(['curl', '-fsSL', '-o', $zip, $configUrl], $log) !== 0) {
            fwrite(STDERR, "Could not download the XRechnung configuration:\n{$log}\n");
            exit(1);
        }
        run(['unzip', '-qo', $zip, '-d', $work], $log);
        @unlink($zip);
    }

    echo "KoSIT validator ready in {$work}\n";
}

// The configuration ZIP either unpacks flat or into a single folder.
if (!is_file($config . '/scenarios.xml')) {
    foreach (glob($work . '/*/scenarios.xml') ?: [] as $scenario) {
        $config = dirname($scenario);
        break;
    }
}

if (!is_file($jar) || !is_file($config . '/scenarios.xml')) {
    fwrite(STDERR, "KoSIT validator missing. Run: php scripts/validate-einvoices.php --fetch\n");
    exit(1);
}

if (run(['java', '-version'], $javaLog) !== 0) {
    fwrite(STDERR, "Java 11+ is required to run the KoSIT validator.\n{$javaLog}\n");
    exit(1);
}

$fixtures = $work . '/fixtures';
$reports  = $work . '/reports';
foreach ([$fixtures, $reports] as $dir) {
    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
    }
}
array_map('unlink', glob($fixtures . '/*.xml') ?: []);
array_map('unlink', glob($reports . '/*') ?: []);

$base = [
    'invoice_number'  => 'INV-ORD-2026-1001',
    'issued_at'       => '2026-12-07 10:00:00',
    'order_number'    => 'ORD-2026-1001',
    'currency'        => 'EUR',
    'shop'            => [
        'company_name'       => 'Vale Demo GmbH',
        'address_1'          => 'Hauptstr. 1',
        'address_2'          => '',
        'city'               => 'Berlin',
        'postcode'           => '10115',
        'country'            => 'DE',
        'phone'              => '+49 30 1234567',
        'email'              => 'shop@example.com',
        'vat_number'         => 'DE123456789',
        'tax_number'         => '12/345/67890',
        'banktransfer_iban'  => 'DE89370400440532013000',
    ],
    'vat_breakdown'   => [['rate' => 19.0, 'net' => 105.00, 'tax' => 19.95]],
    'billing'         => [
        'company_name' => 'Acme GmbH',
        'first_name'   => 'Jane',
        'last_name'    => 'Doe',
        'vat_number'   => 'DE987654321',
        'address_1'    => 'Main St 123',
        'address_2'    => '',
        'city'         => 'Berlin',
        'postcode'     => '10115',
        'country'      => 'DE',
        'email'        => 'jane@example.com',
        'phone'        => '+49 30 7654321',
    ],
    'reverse_charge'  => false,
    'tax_regime'      => 'normal_vat',
    'tax_rate'        => 19.0,
    'tax_zero_reason' => '',
    // Every amount below is internally consistent (gross = net + VAT, and the
    // order invariant total = subtotal + shipping - discount holds): the
    // Schematron rules recompute all totals from the line items.
    'items'           => [[
        'name'       => 'Demo Product',
        'sku'        => 'SKU-1',
        'quantity'   => 1,
        'price'      => 119.00,
        'tax_rate'   => 19.0,
        'tax_amount' => 19.00,
    ]],
    'subtotal' => 119.00,
    'shipping' => 5.95,
    'tax'      => 19.95,
    'discount' => 0.0,
    'total'    => 124.95,
];

$cases = [
    'invoice-taxed.xml'      => [$base, null],
    'invoice-discounted.xml' => [array_replace($base, [
        'invoice_number' => 'INV-ORD-2026-1002',
        'order_number'   => 'ORD-2026-1002',
        'discount'       => 17.85,
        'total'          => 107.10,
        'tax'            => 17.10,
        'vat_breakdown'  => [['rate' => 19.0, 'net' => 90.00, 'tax' => 17.10]],
    ]), null],
    'invoice-correction.xml' => [array_replace($base, [
        'invoice_number' => 'INV-ORD-2026-1003',
        'order_number'   => 'ORD-2026-1003',
    ]), 'INV-ORD-2026-1001'],
    'invoice-two-rates.xml'  => [array_replace($base, [
        'invoice_number' => 'INV-ORD-2026-1004',
        'order_number'   => 'ORD-2026-1004',
        'vat_breakdown'  => [
            ['rate' => 19.0, 'net' => 100.00, 'tax' => 19.00],
            ['rate' => 7.0, 'net' => 50.45, 'tax' => 3.53],
        ],
        'items'    => [
            ['name' => 'Standard', 'quantity' => 1, 'price' => 119.00, 'tax_rate' => 19.0, 'tax_amount' => 19.00],
            ['name' => 'Reduced', 'quantity' => 1, 'price' => 53.98, 'tax_rate' => 7.0, 'tax_amount' => 3.53],
        ],
        'subtotal' => 172.98,
        'shipping' => 0.0,
        'tax'      => 22.53,
        'total'    => 172.98,
    ]), null],
];

$builder = new UblInvoiceXmlBuilder();
$files   = [];

foreach ($cases as $file => [$snapshot, $preceding]) {
    $path          = $fixtures . '/' . $file;
    $files[]       = $path;
    file_put_contents($path, $builder->build(En16931Invoice::fromSnapshot($snapshot, $preceding)));
    echo "Generated {$file}\n";
}

$command = array_merge(
    ['java', '-jar', $jar, '-s', $config . '/scenarios.xml', '-r', $config, '-o', $reports],
    $files,
);

$status   = run($command, $output);
$produced = glob($reports . '/*') ?: [];

// Only the result table is useful here; the report files carry the details.
$lines = preg_split('/\R/', $output) ?: [];
echo implode("\n", array_slice($lines, -18)) . "\n";

// The validator exits 0 even on a usage error, so an empty report directory
// counts as a failure too.
if ($status !== 0 || count($produced) === 0) {
    fwrite(STDERR, "KoSIT validation failed (exit {$status}). Reports: {$reports}\n");
    exit(1);
}

echo "KoSIT accepted every generated invoice.\n";
exit(0);
