<!DOCTYPE html>
<html>
<head>
</head>
<body>
<?php
	require('globals.php');
	$conn = new mysqli(dbserver, dbuser, dbpassword, dbname);
	if ($conn->connect_error) {
		die("Connection failed: " . $conn->connect_error);
	}
	$stmt = $conn->prepare("select ename as NAME, 12*sal as ANNUALSAL from emp WHERE ename=?");
	$name = 'KING';
	$stmt->bind_param("s", $name);
	
	$stmt->execute();	
	$result = $stmt->get_result();
	
	$tableToShow = '<table border="1">';
	
	while ($row = $result->fetch_assoc()) {
		
		$tableToShow .= '<tr>';
			
		$name = $row['NAME'];
		
		$annualsal = $row['ANNUALSAL'];
		
		$tableToShow .='<td>' . $name . '</td>';
		$tableToShow .= '<td>' . $annualsal . '</td>';
		$tableToShow .= '</tr>';
		
	}
	
	echo $tableToShow;
	
	$conn->close();
?>
</body>
</html>