<?php
// Someone opened /portal/ with no job name - send them to the main site.
header('Location: https://wallabyhomes.com/', true, 302);
exit;
