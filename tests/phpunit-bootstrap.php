<?php
// Load the real validation and form helpers. These functions do not connect to MariaDB
// unless a database-backed function is explicitly called by a test.
require_once __DIR__ . '/../database/dbDonors.php';
require_once __DIR__ . '/../database/dbCampaigns.php';
require_once __DIR__ . '/../database/dbOutreach.php';
