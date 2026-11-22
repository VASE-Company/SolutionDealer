<?php defined('BASEPATH') OR exit('No direct script access allowed');
$h = function($text) { return htmlspecialchars((string)$text, ENT_QUOTES, 'UTF-8'); };
?><!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<title>Unificación de stock</title>
<style>
	body { font-family: Arial, Helvetica, sans-serif; font-size: 13px; margin: 24px; color: #222; }
	h1 { font-size: 20px; }
	table { border-collapse: collapse; margin: 8px 0 20px; }
	th, td { border: 1px solid #ccc; padding: 4px 8px; text-align: left; }
	th { background: #f0efec; }
	.btn { display: inline-block; padding: 6px 12px; border-radius: 4px; text-decoration: none; color: #fff; background: #1a5fb4; margin-right: 8px; }
	.warn { background: #f9eeda; padding: 8px; border: 1px solid #e5c07b; }
</style>
</head>
<body>
<h1>Unificación de stock en Depósito Principal</h1>

<p>Depósito principal: <b><?php echo (int)$principalWarehouseId; ?> - <?php echo ($principalNames['warehouse'] != '' ? $h($principalNames['warehouse']) : 'no existe'); ?></b>
 · Empresa principal: <b><?php echo (int)$principalCompanyId; ?> - <?php echo ($principalNames['company'] != '' ? $h($principalNames['company']) : 'no existe'); ?></b></p>

<?php if ((int)$principalCompanyId <= 0) { ?>
	<p class="warn">Falta configurar la empresa principal (PRINCIPAL_COMPANY_ID en controllers/Unification.php).</p>
<?php } ?>

<p>
	<a class="btn" href="<?php echo base_url(); ?>unification/run">Simular</a>
	La simulación hace todo el proceso, muestra el informe y lo deshace: no cambia nada.
</p>

<h2>Corridas anteriores</h2>
<?php if (count($runs) == 0) { ?>
	<p>No hay corridas registradas.</p>
<?php } else { ?>
<table>
	<tr><th>Nro</th><th>Inicio</th><th>Fin</th><th>Usuario</th><th>Estado</th><th>Mensaje</th><th></th></tr>
	<?php foreach ($runs as $run) { ?>
	<tr>
		<td><?php echo (int)$run['id']; ?></td>
		<td><?php echo $h($run['startDate']); ?></td>
		<td><?php echo $h($run['endDate']); ?></td>
		<td><?php echo $h($run['username']); ?></td>
		<td><?php echo $h($run['status']); ?></td>
		<td><?php echo $h($run['message']); ?></td>
		<td><?php if ($run['status'] == 'OK') { ?><a href="<?php echo base_url(); ?>unification/report/<?php echo (int)$run['id']; ?>">Ver informe</a> · <a href="<?php echo base_url(); ?>unification/export/<?php echo (int)$run['id']; ?>">Excel</a><?php } ?></td>
	</tr>
	<?php } ?>
</table>
<?php } ?>
</body>
</html>
