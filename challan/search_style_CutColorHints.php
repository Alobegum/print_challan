<?php
$conn = new mysqli("localhost", "root", "", "textile_db");
if ($conn->connect_error) {
    die("DB connection failed");
}

$term = $_GET['term'] ?? '';
$term = $conn->real_escape_string($term);

$sql = "SELECT DISTINCT style
        FROM bundle_data
        WHERE RIGHT(style, 3) LIKE '%$term%'
        ORDER BY style
        LIMIT 10";

$result = $conn->query($sql);
$suggestions = [];

while ($row = $result->fetch_assoc()) {
    $suggestions[] = [
        "label" => $row['style'],
        "value" => $row['style']
    ];
}

echo json_encode($suggestions);
?>


<?php
// $conn = new mysqli("localhost", "root", "", "textile_db");
// if ($conn->connect_error) {
    // die("DB connection failed");
// }

// $term = $_GET['term'] ?? '';
// $term = $conn->real_escape_string($term);

// $sql = "SELECT DISTINCT style, cut_num, color 
        // FROM bundle_data 
        // WHERE CONCAT(style, '/', cut_num) LIKE '%$term%' OR color LIKE '%$term%'
        // ORDER BY style, cut_num LIMIT 10";

// $result = $conn->query($sql);
// $suggestions = [];

// while ($row = $result->fetch_assoc()) {
    // $label = $row['style'] . '/' . $row['cut_num'] . ' - ' . $row['color'];
    // $value = $row['style'] . '/' . $row['cut_num'];
    // $suggestions[] = ["label" => $label, "value" => $value];
// }

// echo json_encode($suggestions);
// ?>
