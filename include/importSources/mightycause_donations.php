<?php
// Source: Mighty Cause "12 month" donation dump (one row per online or offline gift). Prints nothing on load.
// Becomes: donors (one per person, by email else name + ZIP) and cash gifts. Gifts carry Source "Mighty Cause" and
// Source ID = the dump's Tracking #, so re-importing the same dump skips gifts that are already in FISH Net.
//   * Refund filled in: the row is dropped (no gift was kept).
//   * Fully Anonymous = Yes (or the name "Anonymous"): no donor details, so the gift goes to the anonymous donor;
//     the ZIP is kept in the notes. Nothing is matched on ZIP.
//   * Fee = the dump's Net Cost when it is above 0 (what FISH paid after any fees the donor covered).
//   * Giving Event Name -> Campaign. A name with no open campaign puts that gift in Needs review (Fix to pick one or clear it).
//   * Payment method: Credit Card -> card, Bank Account / PayPal -> online, Check -> check, DAF and anything else -> other.
//   * Platform: Type Offline -> in_person, otherwise mighty_cause.

function mcd_cell(array $row, $heading) {
    return trim((string) ($row[$heading] ?? ''));
}

function mcd_detect(array $workbook) {
    $markers = ['Tracking #', 'Platform Rate', 'Fully Anonymous', 'Fundraiser Tracking ID', 'Donor First Name', 'Net Amount'];
    foreach ($workbook['sheets'] as $sheet) {
        if (count(array_intersect($markers, $sheet['headers'])) >= 5) { return 100; }
    }
    return 0;
}

function mcd_convert(array $workbook) {
    $used = ['Tracking #', 'Type', 'Date', 'Donor First Name', 'Donor Last Name', 'Address', 'City', 'State', 'Zip', 'Email',
             'Dedication Type', 'Dedication Name', 'Source', 'Donation Site', 'Repeats', 'Payment Method', 'Amount', 'Net Cost',
             'Fully Anonymous', 'Giving Event Name', 'Refund'];
    $methods = ['credit card' => 'card', 'bank account' => 'online', 'check' => 'check', 'paypal' => 'online', 'daf' => 'other'];
    $cash = [];
    $donors = [];
    $firstDate = [];
    $ignored = [];
    $dropped = 0;
    $anonymous = 0;

    foreach ($workbook['sheets'] as $sheet) {
        if (!in_array('Tracking #', $sheet['headers'], true)) { continue; }
        foreach ($sheet['headers'] as $h) { if (!in_array($h, $used, true)) { $ignored[$h] = true; } }
        foreach ($sheet['rows'] as $n => $row) {
            if (mcd_cell($row, 'Refund') !== '') { $dropped++; continue; }   // a refunded gift was never kept
            $first = mcd_cell($row, 'Donor First Name');
            $last = mcd_cell($row, 'Donor Last Name');
            $email = strtolower(mcd_cell($row, 'Email'));
            $zip = mcd_cell($row, 'Zip');
            // Excel may return a ZIP code as a decimal even though it is an identifier.
            if (preg_match('/^\d{1,5}\.0+$/', $zip)) {
                $zip = substr($zip, 0, strpos($zip, '.'));
            }
            // Preserve five-digit ZIP formatting, including leading zeroes where possible.
            if (ctype_digit($zip) && strlen($zip) < 5) {
                $zip = str_pad($zip, 5, '0', STR_PAD_LEFT);
            }
            $anon = strcasecmp(mcd_cell($row, 'Fully Anonymous'), 'Yes') === 0 || strcasecmp($first, 'Anonymous') === 0;
            $date = mcd_cell($row, 'Date');
            $net = (float) import_number(mcd_cell($row, 'Net Cost'));
            $ded = mcd_cell($row, 'Dedication Name');
            $notes = [];
            foreach ([['Source', 'Source'], ['Donation Site', 'Site']] as [$col, $label]) {
                if (mcd_cell($row, $col) !== '') { $notes[] = $label . ': ' . mcd_cell($row, $col); }
            }
            $repeats = mcd_cell($row, 'Repeats');
            if ($repeats !== '' && !in_array(strtolower($repeats), ['no', 'once', 'one time', 'one-time'], true)) { $notes[] = 'Repeats: ' . $repeats; }
            if ($anon) { $notes[] = 'Anonymous gift' . ($zip !== '' ? ', ZIP ' . $zip : ''); $anonymous++; }

            $cash[$n] = [
                'Donation date' => $date, 'Donor email' => $anon ? '' : $email, 'Donor ID' => '',
                'Donor first name' => $anon ? '' : $first, 'Donor last name' => $anon ? '' : $last,
                'Amount' => mcd_cell($row, 'Amount'), 'Fee' => $net > 0 ? number_format($net, 2, '.', '') : '',
                'Payment method' => $methods[strtolower(mcd_cell($row, 'Payment Method'))] ?? 'other',
                'Platform' => strcasecmp(mcd_cell($row, 'Type'), 'Offline') === 0 ? 'in_person' : 'mighty_cause',
                'Check number' => '', 'Deposit date' => '', 'Campaign' => mcd_cell($row, 'Giving Event Name'),
                'In honor of' => $ded !== '' ? trim(mcd_cell($row, 'Dedication Type') . ' ' . $ded) : '',
                'Send receipt' => 'No', 'Reason / notes' => mb_substr(implode('; ', $notes), 0, 1000, 'UTF-8'),
                'Source' => 'Mighty Cause', 'Source ID' => mcd_cell($row, 'Tracking #'),
            ];

            if ($anon || ($email === '' && $first === '' && $last === '')) { continue; }
            $key = $email !== '' ? $email : strtolower($first . ' ' . $last . '|' . $zip);
            $when = strtotime(import_date($date));
            if (!isset($donors[$key])) {
                $donors[$key] = [
                    'Donor type' => 'individual', 'First name' => $first, 'Middle name' => '', 'Last name' => $last,
                    'Organization name' => '', 'Organization contact' => '', 'Email' => mcd_cell($row, 'Email'), 'Phone' => '',
                    'Street' => mcd_cell($row, 'Address'), 'City' => mcd_cell($row, 'City'), 'State' => mcd_cell($row, 'State'),
                    'ZIP' => $zip, 'Preferred contact' => '', 'Volunteer' => 'No', 'Email updates' => 'No', 'Mail receipts' => 'No',
                    'Do not contact' => 'No', 'Donor since' => $date, 'Notes' => 'Imported from Mighty Cause',
                ];
                $firstDate[$key] = $when;
                $donors[$key]['_row'] = $n;
            } elseif ($when !== false && ($firstDate[$key] === false || $when < $firstDate[$key])) {
                $donors[$key]['Donor since'] = $date;   // the earliest gift in the file
                $firstDate[$key] = $when;
            }
        }
    }

    $donorRows = [];
    foreach ($donors as $d) { $n = $d['_row']; unset($d['_row']); $donorRows[$n] = $d; }
    $messages = [];
    if ($dropped) { $messages[] = $dropped . ' row' . ($dropped === 1 ? ' had' : 's had') . ' a refund and ' . ($dropped === 1 ? 'was' : 'were') . ' left out.'; }
    if ($anonymous) { $messages[] = $anonymous . ' fully anonymous gift' . ($anonymous === 1 ? ' is' : 's are') . ' filed under the anonymous donor (ZIP kept in the notes).'; }
    return ['rows' => ['donors' => $donorRows, 'cash' => $cash], 'ignored' => array_keys($ignored), 'messages' => $messages];
}

import_source_register([
    'key' => 'mightycause_donations',
    'label' => 'Mighty Cause donations',
    'detect' => 'mcd_detect',
    'convert' => 'mcd_convert',
]);
