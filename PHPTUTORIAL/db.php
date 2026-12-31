<?php
$server= "localhost";
$user_name = "root";
$password = "";
$db_name = "phptutorial_db";

$conn = new mysqli($server, $user_name, $password, $db_name);

// if ($conn->connect_error) {
//     die("Connection failed: " . $conn->connect_error);
// }
?> 