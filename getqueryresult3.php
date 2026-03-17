<!DOCTYPE html>
<html>
<head>
<?php
	require('db.php');
	$conn = connectDB(dbserver, dbuser, dbpassword, dbname);
	$tableToShow = getAllEmps($conn);
?>
</head>
<body>
<div> <?php echo $tableToShow; ?></div>
</body>
<?php
	closeConnection($conn);
?>
</html>