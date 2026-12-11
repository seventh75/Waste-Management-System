<?php
require_once 'config.php';
requireAuth(isset($_GET['ajax']));

// Keep legacy dashboard.php working as a protected alias to landing.php
header('Location: landing.php');
exit;
