<?php
// Source: the Master Donor Database workbook (Mighty Cause era donor tracker). Prints nothing on load.
// Sheets used: "Donors" (the master list) and "Donations" (the same people with notes, volunteer and mailing columns);
// "Bad Emails / Unsubscribe" is applied to the donors. Every other sheet (email lists, mailing short lists, mailing
// costs) is skipped and named in a banner. Becomes donors only; the monthly and yearly totals are not imported.
//   * Type of Donor -> donor type: Foundation Grantor, Donor Advised Fund, Trust -> foundation; Business, Church,
//     Nonprofit, Government, Clubs, Schools, Civic Group, Employer Matching, Facebook -> organization; everything else
//     (Individual, QCD Donor, Board Member, Volunteer, Business Staff, Organization Member, BB&SS) -> individual.
//     The original type is kept in the notes. An "individual" with no person name but an organization name is an organization.
//   * An organization with a person's name gets that person as its contact; an individual with an organization name
//     keeps it in the notes as an affiliation.
//   * "(*keep private*)" in the type sets Do not contact. A current volunteer type or Volunteer = yes sets Volunteer.
//   * EoY Mailing Status -> preferred contact mail. Unsubscribed emails are noted; bounced emails are blanked and noted.
//   * The same person on both sheets becomes one donor (email + name, else name).

function mdb_cell(array $row, $heading) {
    return trim((string) ($row[$heading] ?? ''));
}

function mdb_is_master(array $sheet) {
    return !array_diff(['Business / Foundation Name', 'Donor First Name', 'Donor Last Name', 'Street Address', 'Town'], $sheet['headers']);
}

function mdb_detect(array $workbook) {
    foreach ($workbook['sheets'] as $sheet) {
        if (mdb_is_master($sheet)) { return 100; }
    }
    return 0;
}

/** [donor type, volunteer?, do not contact?] from the "Type of Donor" text, before the name rules. */
function mdb_type($raw) {
    $g = strtolower(trim($raw));
    $private = strpos($g, 'keep private') !== false;
    $g = trim(preg_replace('/\(\*[^)]*\*\)/', '', $g));
    if (preg_match('/^(individual|board member|former board member|volunteer|qcd donor|business staff|organization member|bb)/', $g)) { $type = 'individual'; }
    elseif (preg_match('/foundation|donor advised|trust/', $g)) { $type = 'foundation'; }
    elseif (preg_match('/business|buisness|church|nonprofit|government|club|school|civic|employer|facebook/', $g)) { $type = 'organization'; }
    else { $type = ''; }
    $volunteer = strpos($g, 'volunteer') !== false && strpos($g, 'former') === false;
    return [$type, $volunteer, $private];
}

function mdb_convert(array $workbook) {
    $used = ['Type of Donor', 'Column C', 'Business / Foundation Name', 'Donor First Name', 'Donor Last Name', 'Street Address', 'Town',
             'State', 'Zip', 'Email', 'Volunteer', 'Notes', 'Source', 'EoY Mailing Status'];
    $flags = [];     // email => note about it, from the bad / unsubscribe sheet
    $masters = [];
    $skipped = [];
    foreach ($workbook['sheets'] as $name => $sheet) {
        if (mdb_is_master($sheet)) { $masters[$name] = $sheet; continue; }
        if (count($sheet['headers']) === 2 && strpos($sheet['headers'][0], '@') !== false) {
            // the first row of a headingless list is read as the heading, so it is a record too
            $records = [[$sheet['headers'][0], $sheet['headers'][1]]];
            foreach ($sheet['rows'] as $row) { $records[] = [(string) ($row[$sheet['headers'][0]] ?? ''), (string) ($row[$sheet['headers'][1]] ?? '')]; }
            foreach ($records as [$email, $status]) {
                $email = strtolower(trim($email));
                if ($email === '') { continue; }
                $st = strtolower(trim($status));
                $flags[$email] = strpos($st, 'unsub') !== false ? 'unsubscribed' : (preg_match('/bad|bounce|invalid/', $st) ? 'bounced' : 'status: ' . trim($status));
            }
            continue;
        }
        $skipped[] = $name;
    }
    // "Donors" (the one with a Type of Donor heading) first, so the "Donations" sheet only adds to it.
    uasort($masters, function ($a, $b) { return (int) in_array('Type of Donor', $b['headers'], true) - (int) in_array('Type of Donor', $a['headers'], true); });

    $donors = [];
    $byFull = [];
    $byName = [];
    $ignored = [];
    $unsub = $bounced = 0;
    $offset = 0;
    foreach ($masters as $sheet) {
        foreach ($sheet['headers'] as $h) {
            if (in_array($h, $used, true)) { continue; }
            $ignored[preg_match('/^\d{1,2}\/\d{1,2}\/\d{2,4}$/', $h) ? 'monthly totals' : $h] = true;
        }
        foreach ($sheet['rows'] as $n => $row) {
            $org = mdb_cell($row, 'Business / Foundation Name');
            $first = mdb_cell($row, 'Donor First Name');
            $last = mdb_cell($row, 'Donor Last Name');
            $email = mdb_cell($row, 'Email');
            if ($org === '' && $first === '' && $last === '' && $email === '') { continue; }   // blank or a heading line
            $typeText = mdb_cell($row, 'Type of Donor') !== '' ? mdb_cell($row, 'Type of Donor') : mdb_cell($row, 'Column C');
            [$type, $volunteer, $private] = mdb_type($typeText);
            if ($type === '') { $type = $org !== '' && $first === '' && $last === '' ? 'organization' : ($org !== '' && $typeText === '' ? 'organization' : 'individual'); }
            if ($type === 'individual' && $first === '' && $last === '' && $org !== '') { $type = 'organization'; }
            $isOrg = $type !== 'individual';
            $zip = mdb_cell($row, 'Zip');
            // Remove a decimal suffix from Excel-formatted whole-number ZIP values.
            if (preg_match('/^(\d+)\.0+$/', $zip, $matches)) {
                $zip = $matches[1];
            }
            // Pad shorter ZIP codes with leading zeroes.
            if (ctype_digit($zip) && strlen($zip) < 5) {
                $zip = str_pad($zip, 5, '0', STR_PAD_LEFT);
            }
            $notes = [];
            if ($typeText !== '') { $notes[] = 'Type: ' . $typeText; }
            if (!$isOrg && $org !== '') { $notes[] = 'Affiliation: ' . $org; }
            if (mdb_cell($row, 'Source') !== '') { $notes[] = 'Source: ' . mdb_cell($row, 'Source'); }
            if (mdb_cell($row, 'EoY Mailing Status') !== '') { $notes[] = 'Year-end mailing: ' . mdb_cell($row, 'EoY Mailing Status'); }
            $flag = $flags[strtolower($email)] ?? '';
            if ($flag === 'bounced') { $notes[] = 'Email bounced: ' . $email; $email = ''; $bounced++; }
            elseif ($flag !== '') { $notes[] = 'Email ' . $flag; if ($flag === 'unsubscribed') { $unsub++; } }
            if (mdb_cell($row, 'Notes') !== '') { $notes[] = mdb_cell($row, 'Notes'); }
            $isVol = $volunteer || import_yes(mdb_cell($row, 'Volunteer'));

            $cells = [
                'Donor type' => $type, 'First name' => $isOrg ? '' : $first, 'Middle name' => '', 'Last name' => $isOrg ? '' : $last,
                'Organization name' => $isOrg ? $org : '', 'Organization contact' => $isOrg ? trim($first . ' ' . $last) : '',
                'Email' => $email, 'Phone' => '', 'Street' => mdb_cell($row, 'Street Address'), 'City' => mdb_cell($row, 'Town'),
                'State' => mdb_cell($row, 'State'), 'ZIP' => $zip,
                'Preferred contact' => mdb_cell($row, 'EoY Mailing Status') !== '' ? 'mail' : '',
                'Volunteer' => $isVol ? 'Yes' : 'No', 'Email updates' => ($email !== '' && !$private && $flag !== 'unsubscribed') ? 'Yes' : 'No', 'Mail receipts' => 'No',
                'Do not contact' => $private ? 'Yes' : 'No', 'Donor since' => '', 'Notes' => implode('; ', $notes),
            ];
            $nameKey = strtolower($org . '|' . $first . ' ' . $last);
            $fullKey = strtolower($email) . '|' . $nameKey;
            $hasName = trim($org . $first . $last) !== '';
            $existing = $email !== '' ? ($byFull[$fullKey] ?? null) : null;
            if ($existing === null && $hasName) { $existing = $byName[$nameKey] ?? null; }
            if ($existing !== null) {   // the same person again (a repeated block, or on the other sheet): fill in what is missing
                $d = &$donors[$existing];
                foreach (['Email', 'Street', 'City', 'State', 'ZIP', 'Preferred contact', 'Organization contact'] as $f) {
                    if ($d[$f] === '' && $cells[$f] !== '') { $d[$f] = $cells[$f]; }
                }
                if ($isVol) { $d['Volunteer'] = 'Yes'; }
                if ($private) { $d['Do not contact'] = 'Yes'; }
                foreach ($notes as $note) { if (strpos($d['Notes'], $note) === false) { $d['Notes'] .= ($d['Notes'] === '' ? '' : '; ') . $note; } }
                unset($d);
                continue;
            }
            $cells['Notes'] = 'Imported from the Master Donor Database' . ($cells['Notes'] !== '' ? '; ' . $cells['Notes'] : '');
            $cells['Notes'] = mb_substr($cells['Notes'], 0, 2000, 'UTF-8');
            $key = $offset + $n;
            $donors[$key] = $cells;
            if ($email !== '') { $byFull[$fullKey] = $key; }
            if ($hasName) { $byName[$nameKey] = $key; }
        }
        $offset = 100000;   // the second sheet's rows are numbered from 100001 so they never collide with the first
    }

    $messages = [];
    if ($skipped) { $messages[] = 'Skipped sheet' . (count($skipped) === 1 ? '' : 's') . ' that hold no donor records: ' . implode(', ', $skipped) . '.'; }
    if ($unsub) { $messages[] = $unsub . ' unsubscribed email' . ($unsub === 1 ? ' is' : 's are') . ' noted on the donor.'; }
    if ($bounced) { $messages[] = $bounced . ' bounced email' . ($bounced === 1 ? ' was' : 's were') . ' left blank and noted on the donor.'; }
    if (!$donors) { $messages[] = 'No donor rows were found.'; }
    return ['rows' => ['donors' => $donors], 'ignored' => array_keys($ignored), 'messages' => $messages];
}

import_source_register([
    'key' => 'mightycause_donors',
    'label' => 'Master Donor Database',
    'detect' => 'mdb_detect',
    'convert' => 'mdb_convert',
]);
