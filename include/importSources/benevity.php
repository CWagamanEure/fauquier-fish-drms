<?php
// Source: Benevity disbursement report (employee giving, matching gifts and corporate grants paid to FISH). One row per
// transaction. Prints nothing on load. Becomes cash gifts, plus donors for the people and companies that are named.
//   * Gift amount = Donation Amount. A row of Donation Type "Match" is the company's matching gift: its amount is Match
//     Amount (Donation Amount when that is 0), it is filed under the company as a separate gift and its notes say it is a
//     match. Match Amount on any other row is not imported again (that would count the match twice).
//   * User Donation and User Portfolio Donation: the employee is the donor when named, otherwise the gift is anonymous
//     (Benevity hides the details); the company goes in the notes. Match, Corporate Donation and Corporate Grant rows:
//     the company (Company Name) is the donor, a foundation when its name says so.
//   * "Not shared by donor" means blank. Fee = Cause Support + Merchant + Check fee. Payment: EFT -> online, Check -> check.
//   * Platform "benevity"; Source "Benevity"; Source ID = Transaction ID (a match row adds "-M"), so the same transaction
//     is never imported twice. A comment starting "In honor/memory of" fills In honor of; grant details go in the notes.

function ben_cell(array $row, $heading) {
    $v = trim((string) ($row[$heading] ?? ''));
    return strcasecmp($v, 'Not shared by donor') === 0 ? '' : $v;
}

function ben_detect(array $workbook) {
    $needed = ['Disbursement ID', 'Cause Support Fee', 'Transaction ID', 'Donation Amount', 'Match Amount', 'Donation Type'];
    foreach ($workbook['sheets'] as $sheet) {
        if (!array_diff($needed, $sheet['headers'])) { return 100; }
    }
    return 0;
}

function ben_date($v) {
    return preg_match('/^\d{4}-\d{2}-\d{2}/', $v) ? substr($v, 0, 10) : $v;   // 2026-01-16T00:00:00Z
}

function ben_convert(array $workbook) {
    $used = ['Disbursement Date', 'Payment Method', 'Disbursement From (Grantor)', 'Company Name', 'Corporate / Peer Campaign', 'Community Investment Grant Requirements',
             'Transaction ID', 'Donation Date', 'Donation Amount', 'Match Amount', 'Donation Currency', 'Cause Support Fee', 'Merchant Fee', 'Check Fee',
             'Donation Type', 'Donor First Name', 'Donor Last Name', 'Donor Email', 'Donor Address', 'Donor City', 'Donor State / Province',
             'Donor Zip / Postal Code', 'Donor Comment'];
    $cash = [];
    $donors = [];
    $firstDate = [];
    $ignored = [];
    $zero = $matchSkipped = $anonymous = 0;

    foreach ($workbook['sheets'] as $sheet) {
        if (array_diff(['Transaction ID', 'Donation Amount', 'Donation Type'], $sheet['headers'])) { continue; }
        foreach ($sheet['headers'] as $h) { if (!in_array($h, $used, true)) { $ignored[$h] = true; } }
        foreach ($sheet['rows'] as $n => $row) {
            $type = ben_cell($row, 'Donation Type');
            $isMatch = strcasecmp($type, 'Match') === 0;
            $gift = (float) import_number(ben_cell($row, 'Donation Amount'));
            $match = (float) import_number(ben_cell($row, 'Match Amount'));
            $amount = $isMatch ? ($match > 0 ? $match : $gift) : $gift;
            if ($amount <= 0) { $zero++; continue; }

            $company = ben_cell($row, 'Company Name');
            $first = ben_cell($row, 'Donor First Name');
            $last = ben_cell($row, 'Donor Last Name');
            $email = ben_cell($row, 'Donor Email');
            $date = ben_date(ben_cell($row, 'Donation Date'));
            $corporate = $isMatch || stripos($type, 'corporate') !== false;
            $notes = [];
            if (!$isMatch && $match > 0) {
                $matchSkipped++;
                $notes[] = 'Match listed on this row: ' . number_format($match, 2, '.', '');
            }
            $donorCells = null;   // the donor to create for this gift, if any
            $giftDonor = ['email' => '', 'first' => '', 'last' => '', 'org' => ''];

            if ($corporate && $company !== '') {
                $isFoundation = stripos($company, 'foundation') !== false;
                $giftDonor['org'] = $company;
                $donorKey = 'o|' . strtolower($company);
                $donorCells = [
                    'Donor type' => $isFoundation ? 'foundation' : 'organization', 'First name' => '', 'Middle name' => '', 'Last name' => '',
                    'Organization name' => $company, 'Organization contact' => '', 'Email' => '', 'Phone' => '', 'Street' => '', 'City' => '',
                    'State' => '', 'ZIP' => '', 'Preferred contact' => '', 'Volunteer' => 'No', 'Email updates' => 'No', 'Mail receipts' => 'No',
                    'Do not contact' => 'No', 'Donor since' => $date, 'Notes' => 'Imported from Benevity (corporate giving)',
                ];
                if ($isMatch) {
                    $who = trim($first . ' ' . $last);
                    $notes[] = 'Matching gift' . ($who !== '' ? ' for a donation by ' . $who : '');
                }
            } elseif (!$corporate && $first !== '' && $last !== '') {
                $giftDonor = ['email' => $email, 'first' => $first, 'last' => $last, 'org' => ''];
                $donorKey = $email !== '' ? 'e|' . strtolower($email) : 'n|' . strtolower($first . ' ' . $last);
                $state = strtoupper(ben_cell($row, 'Donor State / Province'));
                $zip = ben_cell($row, 'Donor Zip / Postal Code');
                // Remove Excel's decimal suffix when the ZIP is stored as a number.
                if (preg_match('/^(\d+)\.0+$/', $zip, $matches)) {
                    $zip = $matches[1];
                }
                // Preserve leading zeroes for ZIP codes shorter than five digits.
                if (ctype_digit($zip) && strlen($zip) < 5) {
                    $zip = str_pad($zip, 5, '0', STR_PAD_LEFT);
                }
                $donorCells = [
                    'Donor type' => 'individual', 'First name' => $first, 'Middle name' => '', 'Last name' => $last, 'Organization name' => '',
                    'Organization contact' => '', 'Email' => $email, 'Phone' => '', 'Street' => ben_cell($row, 'Donor Address'),
                    'City' => ben_cell($row, 'Donor City'), 'State' => preg_match('/^[A-Z]{2}$/', $state) ? $state : '', 'ZIP' => $zip,
                    'Preferred contact' => '', 'Volunteer' => 'No', 'Email updates' => 'No', 'Mail receipts' => 'No', 'Do not contact' => 'No',
                    'Donor since' => $date, 'Notes' => 'Imported from Benevity' . ($company !== '' ? '; Company: ' . $company : ''),
                ];
            } else {
                $anonymous++;   // Benevity did not share who gave: the anonymous donor
                if ($company !== '') { $notes[] = 'Company: ' . $company; }
            }
            if ($giftDonor['email'] === '' && $donorCells !== null && $donorCells['Email'] !== '') { $giftDonor['email'] = $donorCells['Email']; }
            if ($donorCells !== null && !$corporate) {
                if ($company !== '') { $notes[] = 'Company: ' . $company; }
            }

            $grant = ben_cell($row, 'Community Investment Grant Requirements');
            if ($grant !== '') {
                $project = preg_match('/Project name:\s*(.*?)\s*(?:::|$)/i', $grant, $m) ? trim($m[1]) : '';
                $ref = preg_match('/Reference #:\s*(\S+)/i', $grant, $m) ? $m[1] : '';
                $notes[] = $project !== '' || $ref !== '' ? 'Grant: ' . trim($project . ($ref !== '' ? ' (ref ' . $ref . ')' : '')) : mb_substr($grant, 0, 200, 'UTF-8');
            }
            $comment = ben_cell($row, 'Donor Comment');
            $honor = '';
            if ($comment !== '') {
                if (preg_match('/^in (?:honor|memory) of\b/i', $comment)) { $honor = mb_substr($comment, 0, 255, 'UTF-8'); }
                else { $notes[] = 'Comment: ' . mb_substr($comment, 0, 300, 'UTF-8'); }
            }
            $currency = ben_cell($row, 'Donation Currency');
            if ($currency !== '' && strcasecmp($currency, 'USD') !== 0) { $notes[] = 'Currency: ' . $currency . ' (not converted)'; }
            if (ben_cell($row, 'Disbursement From (Grantor)') !== '') { $notes[] = 'Paid by: ' . ben_cell($row, 'Disbursement From (Grantor)'); }
            $fee = (float) import_number(ben_cell($row, 'Cause Support Fee')) + (float) import_number(ben_cell($row, 'Merchant Fee')) + (float) import_number(ben_cell($row, 'Check Fee'));
            $pay = strtolower(ben_cell($row, 'Payment Method'));

            $cash[$n] = [
                'Donation date' => $date, 'Donor email' => $giftDonor['email'], 'Donor ID' => '', 'Donor first name' => $giftDonor['first'],
                'Donor last name' => $giftDonor['last'], 'Donor organization' => $giftDonor['org'],
                'Amount' => number_format($amount, 2, '.', ''), 'Fee' => $fee > 0 ? number_format($fee, 2, '.', '') : '',
                'Payment method' => $pay === 'check' ? 'check' : ($pay === 'eft' ? 'online' : 'other'), 'Platform' => 'benevity', 'Check number' => '',
                'Deposit date' => ben_date(ben_cell($row, 'Disbursement Date')), 'Campaign' => '', 'In honor of' => $honor, 'Send receipt' => 'No',
                'Reason / notes' => mb_substr(implode('; ', $notes), 0, 1000, 'UTF-8'),
                'Source' => 'Benevity', 'Source ID' => ben_cell($row, 'Transaction ID') . ($isMatch ? '-M' : ''),
            ];

            if ($donorCells !== null) {
                $when = strtotime(import_date($date));
                if (!isset($donors[$donorKey])) {
                    $donorCells['_row'] = $n;
                    $donors[$donorKey] = $donorCells;
                    $firstDate[$donorKey] = $when;
                } elseif ($when !== false && ($firstDate[$donorKey] === false || $when < $firstDate[$donorKey])) {
                    $donors[$donorKey]['Donor since'] = $date;
                    $firstDate[$donorKey] = $when;
                }
            }
        }
    }

    $donorRows = [];
    foreach ($donors as $d) { $n = $d['_row']; unset($d['_row']); $donorRows[$n] = $d; }
    $messages = [];
    if ($zero) { $messages[] = $zero . ' row' . ($zero === 1 ? ' has' : 's have') . ' no amount and ' . ($zero === 1 ? 'was' : 'were') . ' left out.'; }
    if ($matchSkipped) { $messages[] = $matchSkipped . ' donation row' . ($matchSkipped === 1 ? ' lists' : 's list') . ' a match amount. Matches are imported only from rows of type Match, so they are not counted twice.'; }
    if ($anonymous) { $messages[] = $anonymous . ' gift' . ($anonymous === 1 ? ' has' : 's have') . ' no donor details shared by Benevity and ' . ($anonymous === 1 ? 'is' : 'are') . ' filed under the anonymous donor.'; }
    return ['rows' => ['donors' => $donorRows, 'cash' => $cash], 'ignored' => array_keys($ignored), 'messages' => $messages];
}

import_source_register([
    'key' => 'benevity',
    'label' => 'Benevity',
    'detect' => 'ben_detect',
    'convert' => 'ben_convert',
]);
