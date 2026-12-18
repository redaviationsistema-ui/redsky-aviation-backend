<?php

declare(strict_types=1);

$root = dirname(__DIR__, 2);
chdir($root);
$configuration = $root.'/phpunit.pgsql.xml';
$phpunit = $root.'/vendor/bin/phpunit';
$prepare = $root.'/scripts/testing/prepare-isolated-pgsql.php';
$xmlPath = sys_get_temp_dir().'/a3-pgsql-tests-'.bin2hex(random_bytes(8)).'.xml';
$counts = ['tests' => 0, 'assertions' => 0, 'skipped' => 0, 'failures' => 0, 'errors' => 0];

function run(array $command, string $label): array
{
    $pipes = [];
    $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (! is_resource($process)) throw new RuntimeException("Could not start {$label}.");
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $status = proc_close($process);
    $output = $stdout.$stderr;
    if ($status !== 0) {
        fwrite(STDERR, "\nFAILED: {$label}\n{$output}\n");
        throw new RuntimeException("{$label} exited {$status}.");
    }
    return [$output, $status];
}

function testFilters(string $file, string $phpunit, string $configuration, string $xmlPath): array
{
    run([$phpunit, '--configuration='.$configuration, '--list-tests-xml='.$xmlPath, $file], 'list tests '.$file);
    $xml = simplexml_load_file($xmlPath);
    if ($xml === false) throw new RuntimeException('Could not parse PHPUnit test list.');
    $filters = [];
    foreach ($xml->xpath('//*[local-name()="testMethod"]') as $test) {
        $id = (string) $test['id'];
        $afterClass = substr($id, (int) strrpos($id, '::') + 2);
        [$method, $dataSet] = array_pad(explode('#', $afterClass, 2), 2, null);
        $filter = preg_quote($method, '/');
        if ($dataSet !== null) {
            $filter .= ctype_digit($dataSet)
                ? '#'.$dataSet
                : ' with data set "'.preg_quote($dataSet, '/').'"';
        }
        $filters[] = $filter;
    }
    return $filters;
}

function countResults(string $output, array &$counts, string $label): void
{
    if (preg_match('/Tests:\s*(\d+),\s*Assertions:\s*(\d+)(.*)$/m', $output, $structured)) {
        $counts['tests'] += (int) $structured[1];
        $counts['assertions'] += (int) $structured[2];
        $tail = $structured[3];
        foreach (['skipped' => 'Skipped', 'failures' => 'Failures', 'errors' => 'Errors'] as $key => $labelText) {
            if (preg_match('/'.preg_quote($labelText, '/').':\s*(\d+)/i', $tail, $number)) {
                $counts[$key] += (int) $number[1];
            }
        }
    } elseif (preg_match('/Tests:\s*(.*)$/m', $output, $match)) {
        $summary = $match[1];
        preg_match_all('/(\d+)\s+(passed|skipped|failures?|errors?|incomplete|risky)/i', $summary, $parts, PREG_SET_ORDER);
        foreach ($parts as $part) {
            $number = (int) $part[1];
            $kind = strtolower($part[2]);
            $counts['tests'] += $number;
            if ($kind === 'skipped') $counts['skipped'] += $number;
            if (str_starts_with($kind, 'failure')) $counts['failures'] += $number;
            if (str_starts_with($kind, 'error')) $counts['errors'] += $number;
        }
        if (preg_match('/\((\d+) assertions?\)/', $summary, $assertions)) $counts['assertions'] += (int) $assertions[1];
    } elseif (preg_match('/OK \((\d+) tests?, (\d+) assertions?\)/', $output, $match)) {
        $counts['tests'] += (int) $match[1];
        $counts['assertions'] += (int) $match[2];
    } else {
        throw new RuntimeException("Could not parse PHPUnit result for {$label}.\n{$output}");
    }
}

function prepare(string $prepare): void
{
    run([PHP_BINARY, $prepare], 'verify/reset disposable PostgreSQL schema');
}

function runOneTest(string $file, string $filter, string $phpunit, string $configuration,
    string $prepare, array &$counts): void
{
    prepare($prepare);
    [$output] = run([$phpunit, '--configuration='.$configuration, '--filter='.$filter, $file], $file.' :: '.$filter);
    countResults($output, $counts, $file.' :: '.$filter);
    if (preg_match('/(OK \([^\n]+\)|Tests:\s*[^\n]+)/', $output, $match)) {
        fwrite(STDOUT, basename($file)." :: {$filter} :: {$match[1]}\n");
    }
}

$perTestFiles = [
    'tests/Unit/ReservationPaymentAuthorizationServiceTest.php',
    'tests/Feature/ClientPaymentSecurityTest.php',
    'tests/Feature/StripeFlightCheckoutFlowTest.php',
    'tests/Feature/StripeWebhookClientAuditTest.php',
    'tests/Feature/AvailabilityBlockAuditTest.php',
    'tests/Feature/ContractPdfViewTest.php',
    'tests/Feature/DocuSignWebhookSecurityTest.php',
    'tests/Feature/DocuSignEnvelopeLifecycleTest.php',
    'tests/Feature/ContractSignatureFinancialProtectionTest.php',
    'tests/Feature/CharterPaymentOperationConcurrencyTest.php',
    'tests/Feature/CharterFinancialSummaryTest.php',
    'tests/Feature/CharterManualPaymentSecurityTest.php',
    'tests/Unit/TestDatabaseIsolationGuardTest.php',
    'tests/Feature/EmptyLegPhaseOneTest.php',
    'tests/Feature/EmptyLegConcurrencyTest.php',
    'tests/Feature/ClientAccessBillingFlowTest.php',
    'tests/Feature/FlightMembershipFlowTest.php',
    'tests/Feature/ProviderAircraftSubscriptionFlowTest.php',
];

try {
    foreach ($perTestFiles as $relativeFile) {
        $file = $root.'/'.$relativeFile;
        if (! is_file($file)) throw new RuntimeException("Required regression suite is missing: {$relativeFile}");
        foreach (testFilters($file, $phpunit, $configuration, $xmlPath) as $filter) {
            runOneTest($relativeFile, $filter, $phpunit, $configuration, $prepare, $counts);
        }
    }

    // These suites use DatabaseTransactions and intentionally do not migrate.
    // Run one RefreshDatabase Empty Legs test to create the schema, then keep it
    // intact for both transaction-only suites in this same invocation.
    $phaseOne = 'tests/Feature/EmptyLegPhaseOneTest.php';
    prepare($prepare);
    $setupFilter = testFilters($root.'/'.$phaseOne, $phpunit, $configuration, $xmlPath)[0] ?? null;
    if ($setupFilter === null) throw new RuntimeException('EmptyLegPhaseOneTest has no migration bootstrap test.');
    [$setupOutput] = run([$phpunit, '--configuration='.$configuration, '--filter='.$setupFilter, $phaseOne], 'migrate disposable PG schema');
    // This test already ran and was counted above. Here it only prepares the
    // schema for transaction-only suites, so do not count it twice.

    [$emptyLegOutput] = run([$phpunit, '--configuration='.$configuration,
        $root.'/tests/Feature/EmptyLegPaymentTest.php',
        $root.'/tests/Feature/EmptyLegFinancialPhase6DTest.php'], 'Empty Legs transaction-only financial suites');
    countResults($emptyLegOutput, $counts, 'Empty Legs transaction-only financial suites');
    if (preg_match('/(OK \([^\n]+\)|Tests:\s*[^\n]+)/', $emptyLegOutput, $match)) {
        fwrite(STDOUT, 'Empty Legs payment/refund :: '.$match[1]."\n");
    }

    @unlink($xmlPath);
    fwrite(STDOUT, sprintf("TOTAL: %d tests, %d assertions, %d skipped, %d failures, %d errors\n",
        $counts['tests'], $counts['assertions'], $counts['skipped'], $counts['failures'], $counts['errors']));
} catch (Throwable $exception) {
    @unlink($xmlPath);
    fwrite(STDERR, 'PostgreSQL regression stopped safely: '.$exception->getMessage()."\n");
    exit(1);
}
