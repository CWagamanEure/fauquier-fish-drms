<?php
// The site root (UF2: CASA cleanup). The old CASA home page lived here; FISH NET starts at the dashboard,
// which sends anyone not signed in to login.php.
header('Location: dashboard.php', true, 302);
exit;
