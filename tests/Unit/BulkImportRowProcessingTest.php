<?php
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/database/dbImportsBulk.php';
require_once dirname(__DIR__, 2) . '/include/importBulkReader.php';

final class BulkImportRowProcessingTest extends TestCase
{
    public function test_bulk_grid_reader_preserves_sheet_row_numbers_and_fills_blank_headings(): void
    {
        $parsed = import_grid_to_rows([
            ['', 'Name', 'Name', 'Amount'],
            ['', 'First value', 'Second value', '25'],
            ['Group heading', '', 'Third value', ''],
            ['', '', '', ''],
        ], 10);

        self::assertSame(['Column A', 'Name', 'Name', 'Amount'], $parsed['headers']);
        self::assertSame([2, 3], array_keys($parsed['rows']));
        self::assertSame('Group heading', $parsed['rows'][3]['Column A']);
        self::assertSame('First value', $parsed['rows'][2]['Name']);
        self::assertSame('25', $parsed['rows'][2]['Amount']);
        self::assertNull($parsed['error']);
    }

    public function test_template_headings_are_normalized_and_example_rows_are_recognized(): void
    {
        $exampleRow = [];
        foreach (IMPORT_TYPES['donors']['columns'] as $heading => $definition) {
            $exampleRow[$heading] = $definition[1];
        }

        $cells = import_cells('donors', $exampleRow);
        self::assertTrue(import_is_example('donors', $cells));

        $exampleRow['Email'] = 'real.person@example.test';
        $cells = import_cells('donors', $exampleRow);
        self::assertFalse(import_is_example('donors', $cells));

        $missing = import_missing_headers('cash', ['Donation Date', 'Amount']);
        self::assertContains('Platform', $missing);
        self::assertContains('Payment method', $missing);
        self::assertNotContains('Donation date', $missing);
    }

    public function test_related_rows_are_released_from_donor_not_found_review_when_donor_is_in_same_file(): void
    {
        $cells = [
            'Donor email' => 'NEW.DONOR@example.test',
            'Donor ID' => '',
            'Donor first name' => 'New',
            'Donor last name' => 'Donor',
            'Donor organization' => '',
        ];
        $row = [
            'status' => 'error',
            'errors' => ['No active donor found for NEW.DONOR@example.test.'],
            'match' => null,
        ];
        $pending = [
            'email' => ['new.donor@example.test' => true],
            'name' => ['new donor' => true],
        ];

        $result = bulk_pending_donor_rule('cash', $cells, $row, $pending);

        self::assertSame('ready', $result['status']);
        self::assertSame([], $result['errors']);
    }

    public function test_related_rows_stay_in_review_when_they_have_other_errors_or_an_explicit_donor_id(): void
    {
        $pending = ['email' => ['known@example.test' => true], 'name' => ['known donor' => true]];
        $cells = [
            'Donor email' => 'known@example.test',
            'Donor ID' => '',
            'Donor first name' => 'Known',
            'Donor last name' => 'Donor',
            'Donor organization' => '',
        ];
        $rowWithOtherError = [
            'status' => 'error',
            'errors' => ['No active donor found for known@example.test.', 'Amount must be greater than zero.'],
            'match' => null,
        ];
        $resultWithOtherError = bulk_pending_donor_rule('cash', $cells, $rowWithOtherError, $pending);
        self::assertSame('error', $resultWithOtherError['status']);
        self::assertCount(2, $resultWithOtherError['errors']);

        $cells['Donor ID'] = '123';
        $rowWithId = [
            'status' => 'error',
            'errors' => ['No active donor found for donor #123.'],
            'match' => null,
        ];
        $resultWithId = bulk_pending_donor_rule('cash', $cells, $rowWithId, $pending);
        self::assertSame('error', $resultWithId['status']);
    }
}
