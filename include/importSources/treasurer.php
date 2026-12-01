<?php
// Source: the Treasurer's monthly dump. It is a report, not a table: donors are grouped under a type heading in
// column B (Business, Church, Individual, ...) with "Total ..." lines between the groups. Prints nothing on load.
// Columns used: Date, Amount, Name, Name Address, Name E-Mail, Item, Account, and column B (the group heading).
// Becomes: donors (one per email, else per name) and cash gifts.
//   * Group -> donor type: Individual / Board Member / Volunteer -> individual; Foundation and Donor Advised Fund ->
//     foundation; the rest -> organization. Individuals are named "Last, First M"; the group is kept in the notes.
//   * Name Address is one string, so it is split into street, city, state and ZIP with a best guess (a street type
//     word ends the street). When it cannot be split it is kept whole in the donor's notes instead.
//   * Payment method and platform are not in the dump: both are "other". Item (program) and Account (fund) go in the notes.
//   * Source "Treasurer"; Source ID = a code from date, amount and name, so importing the same dump again skips the
//     gifts already imported (two identical gifts on one day each get their own number).
//   * Mighty Cause and Benevity lines are deposits of gifts that arrive through their own dumps, so they are left out
//     here (they would count twice).

const TRS_PASSTHROUGH = '/mighty ?cause|benevity/i';
const TRS_STREET_TYPES = 'Street|St|Road|Rd|Drive|Dr|Lane|Ln|Court|Ct|Circle|Cir|Avenue|Ave|Place|Pl|Trail|Trl|Way|Boulevard|Blvd|Pike|Highway|Hwy|Terrace|Ter|Parkway|Pkwy|Loop|Square|Sq';

function trs_cell(array $row, $heading) {
    return trim((string) ($row[$heading] ?? ''));
}

function trs_detect(array $workbook) {
    $needed = ['Date', 'Amount', 'Name', 'Name Address', 'Name E-Mail', 'Item', 'Account'];
    foreach ($workbook['sheets'] as $sheet) {
        if (!array_diff($needed, $sheet['headers'])) { return 100; }
    }
    return 0;
}

/** individual | organization | foundation, from the group heading (and the name's shape when the heading is unknown). */
function trs_group_type($group, $name) {
    $g = strtolower($group);
    if (preg_match('/^individual|board member|volunteer/', $g)) { return 'individual'; }
    if (preg_match('/foundation|donor advised/', $g)) { return 'foundation'; }
    if (preg_match('/business|church|government|nonprofit|club|school|civic|organization|employer/', $g)) { return 'organization'; }
    return strpos($name, ',') !== false ? 'individual' : 'organization';
}

/** "Last, First M" (or "First Last") -> [first, middle, last]. */
function trs_split_name($name) {
    $name = trim(preg_replace('/\s+/', ' ', $name));
    if (strpos($name, ',') !== false) {
        [$last, $rest] = array_map('trim', explode(',', $name, 2));
    } else {
        $parts = explode(' ', $name);
        $last = array_pop($parts);
        $rest = implode(' ', $parts);
    }
    $tokens = $rest === '' ? [] : explode(' ', $rest);
    $middle = '';
    if (count($tokens) > 1 && preg_match('/^[A-Za-z]\.?$/', end($tokens))) { $middle = rtrim(array_pop($tokens), '.'); }
    return [implode(' ', $tokens), $middle, $last];
}

/** "6509 Rockbridge Street Warrenton, VA 20187" -> street, city, state, zip, plus a note for anything left over. */
function trs_parse_address($raw) {
    $raw = trim(preg_replace('/\s+/', ' ', (string) $raw));
    $out = ['street' => '', 'city' => '', 'state' => '', 'zip' => '', 'note' => '', 'raw' => $raw];
    if ($raw === '') { return $out; }
    $flag = preg_match('/do not mail|returned|not deliv|don\'?t send/i', $raw) ? $raw : '';
    if (!preg_match('/^(.*?)[,\s]+([A-Z]{2})\s+(\d{5}(?:-\d{4})?)$/', $raw, $m)) { $out['note'] = $raw; return $out; }
    $pre = trim($m[1], " ,");
    $prefix = '';
    if (preg_match('/\bP\.?\s?O\.?\s*Box\s*\d+/i', $pre, $b, PREG_OFFSET_CAPTURE)) {   // PO Box 338 The Plains
        $street = $b[0][0];
        $city = trim(substr($pre, $b[0][1] + strlen($b[0][0])), " ,");
        $prefix = trim(substr($pre, 0, $b[0][1]), " ,");
    } else {
        if (!preg_match_all('/\b(?:' . TRS_STREET_TYPES . ')\b\.?/i', $pre, $t, PREG_OFFSET_CAPTURE)) { $out['note'] = $raw; return $out; }
        $last = end($t[0]);
        $end = $last[1] + strlen($last[0]);
        $core = substr($pre, 0, $end);
        $rest = trim(substr($pre, $end), " ,");
        $units = '';
        while (preg_match('/^(?:#\s*[\w-]+|(?:Suite|Ste|Apt|Unit|Lot)\.?\s*[\w-]+)\s*,?\s*/i', $rest, $u)) {   // 5500 Cherokee Avenue #550 Alexandria
            $units .= ' ' . trim($u[0], " ,");
            $rest = substr($rest, strlen($u[0]));
        }
        $city = trim($rest, " ,");
        $tokens = explode(' ', $core);
        $house = null;
        foreach ($tokens as $i => $tok) { if ($i < count($tokens) - 1 && preg_match('/^\d/', $tok)) { $house = $i; } }
        if ($house === null) { $out['note'] = $raw; return $out; }
        $prefix = trim(implode(' ', array_slice($tokens, 0, $house)), " ,");
        $street = trim(implode(' ', array_slice($tokens, $house)) . $units, " ,");
    }
    if ($city === '' || $street === '') { $out['note'] = $raw; return $out; }
    $out['street'] = $street; $out['city'] = $city; $out['state'] = $m[2]; $out['zip'] = $m[3];
    $out['note'] = $flag !== '' ? $flag : ($prefix !== '' ? 'Address line: ' . $prefix : '');
    $out['raw'] = '';
    return $out;
}

function trs_convert(array $workbook) {
    $cash = [];
    $donors = [];
    $firstDate = [];
    $seenGifts = [];
    $left = 0;
    $unsplit = 0;

    foreach ($workbook['sheets'] as $sheet) {
        if (!in_array('Name E-Mail', $sheet['headers'], true)) { continue; }
        $group = '';
        foreach ($sheet['rows'] as $n => $row) {
            $date = trs_cell($row, 'Date');
            $amount = trs_cell($row, 'Amount');
            $name = trs_cell($row, 'Name');
            if ($date === '' || $amount === '' || $name === '') {   // a group heading, a "Total ..." line or a blank
                $label = trs_cell($row, 'Column B');
                if ($label !== '' && stripos($label, 'total ') !== 0) { $group = $label; }
                continue;
            }
            if (preg_match(TRS_PASSTHROUGH, $name)) { $left++; continue; }

            $type = trs_group_type($group, $name);
            $isOrg = $type !== 'individual';
            [$first, $middle, $last] = $isOrg ? ['', '', ''] : trs_split_name($name);
            $emailRaw = trs_cell($row, 'Name E-Mail');
            $email = strtolower($emailRaw);
            $item = trs_cell($row, 'Item');
            $program = preg_replace('/^[A-Z\/ ]+:/', '', $item);
            $giftNotes = [];
            if ($program !== '') { $giftNotes[] = 'Program: ' . trim($program); }
            if (trs_cell($row, 'Account') !== '') { $giftNotes[] = 'Fund: ' . trs_cell($row, 'Account'); }

            $idKey = $date . '|' . $amount . '|' . strtolower($name);
            $seenGifts[$idKey] = ($seenGifts[$idKey] ?? 0) + 1;
            $cash[$n] = [
                'Donation date' => $date, 'Donor email' => $emailRaw, 'Donor ID' => '',
                'Donor first name' => $first, 'Donor last name' => $last, 'Donor organization' => $isOrg ? $name : '',
                'Amount' => $amount, 'Fee' => '', 'Payment method' => 'other', 'Platform' => 'other', 'Check number' => '',
                'Deposit date' => '', 'Campaign' => '', 'In honor of' => '', 'Send receipt' => 'No',
                'Reason / notes' => mb_substr(implode('; ', $giftNotes), 0, 1000, 'UTF-8'),
                'Source' => 'Treasurer', 'Source ID' => substr(md5($idKey), 0, 16) . '-' . $seenGifts[$idKey],
            ];

            $key = $email !== '' ? $email : strtolower($name);
            $when = strtotime(import_date($date));
            if (!isset($donors[$key])) {
                $addr = trs_parse_address(trs_cell($row, 'Name Address'));
                $notes = ['Imported from the Treasurer dump' . ($group !== '' ? ' (' . $group . ')' : '')];
                if ($addr['raw'] !== '') { $notes[] = 'Address on file: ' . $addr['raw']; $unsplit++; }
                elseif ($addr['note'] !== '') { $notes[] = $addr['note']; }
                $donors[$key] = [
                    'Donor type' => $type, 'First name' => $first, 'Middle name' => $middle, 'Last name' => $last,
                    'Organization name' => $isOrg ? $name : '', 'Organization contact' => '', 'Email' => $emailRaw, 'Phone' => '',
                    'Street' => $addr['street'], 'City' => $addr['city'], 'State' => $addr['state'], 'ZIP' => $addr['zip'],
                    'Preferred contact' => '',
                    'Volunteer' => (stripos($group, 'volunteer') !== false && stripos($group, 'former') === false) ? 'Yes' : 'No',
                    'Email updates' => 'No', 'Mail receipts' => 'No', 'Do not contact' => 'No', 'Donor since' => $date,
                    'Notes' => mb_substr(implode('; ', $notes), 0, 2000, 'UTF-8'), '_row' => $n,
                ];
                $firstDate[$key] = $when;
            } elseif ($when !== false && ($firstDate[$key] === false || $when < $firstDate[$key])) {
                $donors[$key]['Donor since'] = $date;
                $firstDate[$key] = $when;
            }
        }
    }

    $donorRows = [];
    foreach ($donors as $d) { $n = $d['_row']; unset($d['_row']); $donorRows[$n] = $d; }
    $messages = [];
    if ($left) { $messages[] = $left . ' line' . ($left === 1 ? ' is a deposit' : 's are deposits') . ' from Mighty Cause or Benevity and ' . ($left === 1 ? 'was' : 'were') . ' left out: those gifts arrive through their own dumps.'; }
    if ($unsplit) { $messages[] = $unsplit . ' address' . ($unsplit === 1 ? ' could' : 'es could') . ' not be split into street, city, state and ZIP; ' . ($unsplit === 1 ? 'it is' : 'they are') . ' saved in the donor\'s notes instead.'; }
    return ['rows' => ['donors' => $donorRows, 'cash' => $cash], 'ignored' => [], 'messages' => $messages];
}

import_source_register([
    'key' => 'treasurer',
    'label' => 'Treasurer\'s dump',
    'detect' => 'trs_detect',
    'convert' => 'trs_convert',
]);
