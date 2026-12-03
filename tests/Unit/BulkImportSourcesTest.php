<?php
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/database/dbImportsBulk.php';
require_once dirname(__DIR__, 2) . '/include/importBulkReader.php';

final class BulkImportSourcesTest extends TestCase
{
    private function workbook(array $headers, array $rows = [], string $sheetName = 'Sheet1'): array
    {
        $mapped = [];
        foreach ($rows as $index => $values) {
            $mapped[$index + 2] = array_combine($headers, array_pad($values, count($headers), ''));
        }

        return [
            'file' => 'unit-test.csv',
            'sheets' => [
                $sheetName => ['headers' => $headers, 'rows' => $mapped],
            ],
        ];
    }

    public function test_all_four_supported_sources_are_detected_and_unknown_files_are_rejected(): void
    {
        $cases = [
            'mightycause_donations' => $this->workbook([
                'Tracking #', 'Platform Rate', 'Fully Anonymous', 'Fundraiser Tracking ID', 'Donor First Name', 'Net Amount',
            ]),
            'mightycause_donors' => $this->workbook([
                'Business / Foundation Name', 'Donor First Name', 'Donor Last Name', 'Street Address', 'Town',
            ]),
            'treasurer' => $this->workbook([
                'Date', 'Amount', 'Name', 'Name Address', 'Name E-Mail', 'Item', 'Account',
            ]),
            'benevity' => $this->workbook([
                'Disbursement ID', 'Cause Support Fee', 'Transaction ID', 'Donation Amount', 'Match Amount', 'Donation Type',
            ]),
        ];

        foreach ($cases as $expectedKey => $workbook) {
            [$source, $error] = import_detect_source($workbook);
            self::assertNull($error, $expectedKey . ' should be recognized');
            self::assertSame($expectedKey, $source['key']);
        }

        [$source, $error] = import_detect_source($this->workbook(['Name', 'Email', 'Amount']));
        self::assertNull($source);
        self::assertStringContainsString('not recognized', $error);
    }

    public function test_mightycause_donations_convert_tracking_ids_and_leave_refunds_out(): void
    {
        $headers = [
            'Tracking #', 'Type', 'Date', 'Donor First Name', 'Donor Last Name', 'Address', 'City', 'State', 'Zip', 'Email',
            'Payment Method', 'Amount', 'Net Cost', 'Fully Anonymous', 'Platform Rate', 'Fundraiser Tracking ID', 'Net Amount',
            'Refund', 'Source', 'Donation Site', 'Repeats', 'Dedication Type', 'Dedication Name', 'Giving Event Name',
        ];
        $workbook = $this->workbook($headers, [
            ['MC-UNIT-1', 'Online', '11/20/2026', 'Avery', 'Example', '', '', 'VA', '20186', 'avery@example.test', 'Credit Card', '25.00', '', 'No', '', '', '25.00', '', '', '', '', '', '', ''],
            ['MC-REFUND', 'Online', '11/21/2026', 'Refund', 'Example', '', '', 'VA', '20186', 'refund@example.test', 'Credit Card', '10.00', '', 'No', '', '', '10.00', 'Refunded', '', '', '', '', '', ''],
        ]);

        $converted = mcd_convert($workbook);

        self::assertCount(1, $converted['rows']['cash']);
        self::assertSame('MC-UNIT-1', $converted['rows']['cash'][2]['Source ID']);
        self::assertSame('Mighty Cause', $converted['rows']['cash'][2]['Source']);
        self::assertSame('card', $converted['rows']['cash'][2]['Payment method']);
        self::assertCount(1, $converted['rows']['donors']);
        self::assertSame('avery@example.test', $converted['rows']['donors'][2]['Email']);
        self::assertStringContainsString('1 row had a refund', implode(' ', $converted['messages']));
    }

    public function test_master_donor_conversion_applies_bounced_and_unsubscribed_email_rules(): void
    {
        $masterHeaders = [
            'Type of Donor', 'Business / Foundation Name', 'Donor First Name', 'Donor Last Name',
            'Street Address', 'Town', 'State', 'Zip', 'Email', 'Volunteer', 'Notes', 'Source', 'EoY Mailing Status',
        ];
        $masterRows = [
            ['Individual', '', 'Bree', 'Bounced', '', 'Warrenton', 'VA', '20186', 'bree@example.test', 'No', '', '', ''],
            ['Volunteer', '', 'Uma', 'Unsubscribed', '', 'Warrenton', 'VA', '20186', 'uma@example.test', 'No', '', '', 'Mail'],
        ];
        $flagSheet = [
            'headers' => ['bree@example.test', 'Bounced'],
            'rows' => [2 => ['bree@example.test' => 'uma@example.test', 'Bounced' => 'Unsubscribed']],
        ];
        $workbook = [
            'file' => 'master-donors.xlsx',
            'sheets' => [
                'Donors' => $this->workbook($masterHeaders, $masterRows)['sheets']['Sheet1'],
                'Bad Emails / Unsubscribe' => $flagSheet,
            ],
        ];

        $converted = mdb_convert($workbook);
        $donors = array_values($converted['rows']['donors']);
        $bounced = $donors[0];
        $unsubscribed = $donors[1];

        self::assertSame('', $bounced['Email']);
        self::assertSame('No', $bounced['Email updates']);
        self::assertStringContainsString('Email bounced: bree@example.test', $bounced['Notes']);
        self::assertSame('uma@example.test', $unsubscribed['Email']);
        self::assertSame('No', $unsubscribed['Email updates']);
        self::assertStringContainsString('Email unsubscribed', $unsubscribed['Notes']);
    }

    public function test_benevity_conversion_handles_individual_and_matching_gifts(): void
    {
        $headers = [
            'Disbursement ID', 'Disbursement Date', 'Payment Method', 'Transaction ID', 'Donation Date', 'Donation Amount',
            'Match Amount', 'Donation Currency', 'Cause Support Fee', 'Merchant Fee', 'Check Fee', 'Donation Type',
            'Company Name', 'Donor First Name', 'Donor Last Name', 'Donor Email', 'Donor Address', 'Donor City',
            'Donor State / Province', 'Donor Zip / Postal Code', 'Donor Comment',
        ];
        $workbook = $this->workbook($headers, [
            ['D-1', '2026-11-22T00:00:00Z', 'EFT', 'TX-IND-1', '2026-11-20T00:00:00Z', '40.00', '10.00', 'USD', '1.00', '0.50', '0.00', 'User Donation', '', 'Casey', 'Example', 'casey@example.test', '1 Main St', 'Warrenton', 'va', '20186', 'In honor of Pat'],
            ['D-2', '2026-11-23T00:00:00Z', 'Check', 'TX-MATCH-1', '2026-11-21T00:00:00Z', '40.00', '20.00', 'USD', '0.00', '0.00', '1.00', 'Match', 'Example Foundation', 'Casey', 'Example', 'casey@example.test', '', '', '', '', ''],
        ]);

        $converted = ben_convert($workbook);
        $cash = array_values($converted['rows']['cash']);
        $donors = array_values($converted['rows']['donors']);

        self::assertCount(2, $cash);
        self::assertSame('40.00', $cash[0]['Amount']);
        self::assertSame('1.50', $cash[0]['Fee']);
        self::assertSame('benevity', $cash[0]['Platform']);
        self::assertSame('TX-IND-1', $cash[0]['Source ID']);
        self::assertSame('In honor of Pat', $cash[0]['In honor of']);
        self::assertSame('20.00', $cash[1]['Amount']);
        self::assertSame('TX-MATCH-1-M', $cash[1]['Source ID']);
        self::assertSame('Example Foundation', $cash[1]['Donor organization']);
        self::assertSame('foundation', $donors[1]['Donor type']);
    }

    public function test_treasurer_conversion_builds_donor_and_stable_source_id(): void
    {
        $headers = ['Date', 'Amount', 'Name', 'Name Address', 'Name E-Mail', 'Item', 'Account'];
        $workbook = $this->workbook($headers, [
            ['11/18/2026', '75.00', 'Example, Taylor', '12 Main Street Warrenton, VA 20186', 'taylor@example.test', 'FOOD: Pantry', 'General'],
        ]);

        $converted = trs_convert($workbook);
        $cash = array_values($converted['rows']['cash']);
        $donors = array_values($converted['rows']['donors']);

        self::assertCount(1, $cash);
        self::assertSame('Treasurer', $cash[0]['Source']);
        self::assertMatchesRegularExpression('/^[a-f0-9]{16}-1$/', $cash[0]['Source ID']);
        self::assertSame('Taylor', $donors[0]['First name']);
        self::assertSame('Example', $donors[0]['Last name']);
        self::assertSame('taylor@example.test', $donors[0]['Email']);
    }
}
