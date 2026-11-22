<?php defined('BASEPATH') OR exit('No direct script access allowed');
$h = function($text) { return htmlspecialchars((string)$text, ENT_QUOTES, 'UTF-8'); };
$n = function($value, $decimals=2) { return number_format((float)$value, $decimals, ',', '.'); };
$wh = function($id) use ($report, $h) {
	return (isset($report['warehouseNames'][(int)$id]) ? $h($report['warehouseNames'][(int)$id]) : 'id '.(int)$id);
};
?><!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<title>Unificación de stock - <?php echo ($simulation ? 'Simulación' : 'Informe'); ?></title>
<style>
	body { font-family: Arial, Helvetica, sans-serif; font-size: 13px; margin: 24px; color: #222; }
	h1 { font-size: 20px; } h2 { font-size: 16px; margin-top: 28px; border-bottom: 1px solid #ccc; padding-bottom: 4px; }
	table { border-collapse: collapse; margin: 8px 0 12px; }
	th, td { border: 1px solid #ccc; padding: 4px 8px; text-align: left; vertical-align: top; }
	th { background: #f0efec; }
	td.num, th.num { text-align: right; }
	.ok { background: #e5f4e4; padding: 8px; border: 1px solid #8fc98b; }
	.err { background: #fbebeb; padding: 8px; border: 1px solid #e08b8b; }
	.warn { background: #f9eeda; padding: 8px; border: 1px solid #e5c07b; }
	.sim { background: #e7f1fb; padding: 8px; border: 1px solid #8bb4e0; font-weight: bold; }
	.btn { display: inline-block; padding: 6px 12px; border-radius: 4px; text-decoration: none; color: #fff; background: #c01c28; }
	.muted { color: #666; }
	@media print { .noprint { display: none; } }
</style>
</head>
<body>

<h1>Unificación de stock en Depósito Principal</h1>
<p class="noprint"><a href="<?php echo base_url(); ?>unification">Volver</a>
<?php if (!empty($report)) { ?>
	· <a href="<?php echo base_url(); ?>unification/export<?php echo ($simulation ? '' : '/'.(int)$report['run']['id']); ?>">Exportar a Excel</a>
	<?php if ($simulation) { ?><span class="muted">(vuelve a simular para generar el archivo; puede tardar lo mismo que la simulación)</span><?php } ?>
<?php } ?>
</p>

<?php if ($simulation && $result['ok']) { ?>
	<p class="sim">SIMULACIÓN: se hizo todo el proceso y se deshizo. No se modificó nada.</p>
<?php } ?>

<?php if (count($result['errors']) > 0) { ?>
	<div class="err"><b>No se pudo completar el proceso. No se modificó nada.</b>
		<ul><?php foreach ($result['errors'] as $error) { ?><li><?php echo $error; ?></li><?php } ?></ul>
	</div>
<?php } ?>

<?php if (count($result['warnings']) > 0) { ?>
	<div class="warn"><b>Advertencias</b>
		<ul><?php foreach ($result['warnings'] as $warning) { ?><li><?php echo $h($warning); ?></li><?php } ?></ul>
	</div>
<?php } ?>

<?php if (!empty($report)) {
	$run = $report['run'];
	$summary = $report['summary'];
	$count = function($action) use ($summary) { return (isset($summary[$action]) ? (int)$summary[$action]['records'] : 0); };
	$qty = function($action) use ($summary) { return (isset($summary[$action]) ? (float)$summary[$action]['quantity'] : 0); };
	$check = $report['check'];
?>

<p>
	<?php echo ($simulation ? 'Simulación' : 'Corrida Nro '.(int)$run['id']); ?> ·
	Inicio <?php echo $h($run['startDate']); ?> · Fin <?php echo $h($run['endDate']); ?> ·
	Depósito principal: <b><?php echo (int)$run['principalWarehouseId']; ?> - <?php echo $h($report['principalNames']['warehouse']); ?></b> ·
	Empresa principal: <b><?php echo (int)$run['principalCompanyId']; ?> - <?php echo $h($report['principalNames']['company']); ?></b>
</p>

<h2>Resumen</h2>
<table>
	<tr><th>Concepto</th><th class="num">Cantidad</th></tr>
	<tr><td>Empresas que pasaron al depósito principal</td><td class="num"><?php echo $count('COMPANY_WAREHOUSE'); ?></td></tr>
	<tr><td>Pedidos movidos completos al principal</td><td class="num"><?php echo $count('ORDER_MOVED'); ?></td></tr>
	<tr><td>Pedidos divididos (pedido nuevo con sus faltantes)</td><td class="num"><?php echo $count('ORDER_CREATED'); ?></td></tr>
	<tr><td>Ítems con faltante cancelado en el pedido original</td><td class="num"><?php echo $count('ITEM_CANCELED'); ?> (<?php echo $n($qty('ITEM_CANCELED')); ?> unidades)</td></tr>
	<tr><td>Lotes trasladados al principal</td><td class="num"><?php echo $count('TRANSFER_LOT'); ?> (<?php echo $n($qty('TRANSFER_LOT')); ?> unidades)</td></tr>
	<tr><td>Reservas creadas para cubrir faltantes</td><td class="num"><?php echo $count('RESERVATION'); ?> (<?php echo $n($qty('RESERVATION')); ?> unidades)</td></tr>
</table>

<h2>Stock antes y después</h2>
<p>Solo artículos que manejan stock. Disponible = físico − reservado pendiente de entregar.</p>
<table>
	<tr><th>Depósito</th>
		<th class="num">Físico antes</th><th class="num">Físico después</th>
		<th class="num">Reservado antes</th><th class="num">Reservado después</th>
		<th class="num">Disponible antes</th><th class="num">Disponible después</th>
		<th class="num">Faltante antes</th><th class="num">Faltante después</th></tr>
	<?php foreach ($report['totalsByWarehouse'] as $warehouseId => $moments) {
		$b = (isset($moments['BEFORE']) ? $moments['BEFORE'] : array('physical'=>0,'reserved'=>0,'available'=>0,'outOfStock'=>0));
		$a = (isset($moments['AFTER']) ? $moments['AFTER'] : array('physical'=>0,'reserved'=>0,'available'=>0,'outOfStock'=>0)); ?>
	<tr><td><?php echo $wh($warehouseId); ?></td>
		<td class="num"><?php echo $n($b['physical']); ?></td><td class="num"><?php echo $n($a['physical']); ?></td>
		<td class="num"><?php echo $n($b['reserved']); ?></td><td class="num"><?php echo $n($a['reserved']); ?></td>
		<td class="num"><?php echo $n($b['available']); ?></td><td class="num"><?php echo $n($a['available']); ?></td>
		<td class="num"><?php echo $n($b['outOfStock']); ?></td><td class="num"><?php echo $n($a['outOfStock']); ?></td></tr>
	<?php } ?>
	<tr><th>Total</th>
		<th class="num"><?php echo $n($report['totals']['BEFORE']['physical']); ?></th><th class="num"><?php echo $n($report['totals']['AFTER']['physical']); ?></th>
		<th class="num"><?php echo $n($report['totals']['BEFORE']['reserved']); ?></th><th class="num"><?php echo $n($report['totals']['AFTER']['reserved']); ?></th>
		<th class="num"><?php echo $n($report['totals']['BEFORE']['available']); ?></th><th class="num"><?php echo $n($report['totals']['AFTER']['available']); ?></th>
		<th class="num"><?php echo $n($report['totals']['BEFORE']['outOfStock']); ?></th><th class="num"><?php echo $n($report['totals']['AFTER']['outOfStock']); ?></th></tr>
</table>

<p class="<?php echo ($check['ok'] ? 'ok' : 'err'); ?>">
	Control: disponible total antes <b><?php echo $n($check['availableBefore']); ?></b>
	− reservado durante la unificación <b><?php echo $n($check['reservedDuringRun']); ?></b>
	= <b><?php echo $n($check['availableBefore'] - $check['reservedDuringRun']); ?></b>;
	disponible total después <b><?php echo $n($check['availableAfter']); ?></b>.
	<?php echo ($check['ok'] ? 'Cierra.' : 'NO CIERRA: revisar antes de ejecutar.'); ?>
</p>

<h2>Por qué baja el disponible: stock que pasó a cubrir faltantes</h2>
<?php if (count($report['reservations']) == 0) { ?>
	<p>No se creó ninguna reserva: el disponible general no cambia.</p>
<?php } else { ?>
	<p>Stock de una empresa usado para pedidos de otra (el valor es el precio del lote reservado):</p>
	<table>
		<tr><th>Stock de</th><th>Cubrió pedidos de</th><th class="num">Unidades</th><th class="num">Valor</th></tr>
		<?php foreach ($report['companyCoverage'] as $row) { ?>
		<tr><td><?php echo $h($row['originCompanyDescription']); ?></td><td><?php echo $h($row['orderCompanyDescription']); ?></td>
			<td class="num"><?php echo $n($row['quantity']); ?></td><td class="num"><?php echo $n($row['amount']); ?></td></tr>
		<?php } ?>
	</table>

	<p>Detalle de cada reserva:</p>
	<table>
		<tr><th>Artículo</th><th>Pedido</th><th>Empresa del pedido</th><th>Stock del depósito</th><th class="num">Unidades</th><th class="num">Precio</th><th class="num">Valor</th></tr>
		<?php foreach ($report['reservations'] as $row) { ?>
		<tr><td><?php echo $h($row['code'].' - '.$row['description']); ?></td>
			<td><?php echo (int)$row['orderId']; ?></td>
			<td><?php echo $h($row['orderCompanyDescription']); ?></td>
			<td><?php echo $wh($row['fromWarehouseId']); ?></td>
			<td class="num"><?php echo $n($row['quantity']); ?></td>
			<td class="num"><?php echo $n($row['unitPrice']); ?></td>
			<td class="num"><?php echo $n($row['quantity'] * $row['unitPrice']); ?></td></tr>
		<?php } ?>
	</table>
<?php } ?>

<?php if (count($report['changedArticles']) > 0) { ?>
	<p>Artículos cuyo disponible general cambió (suma de todos los depósitos):</p>
	<table>
		<tr><th>Artículo</th><th class="num">Disponible antes</th><th class="num">Disponible después</th><th class="num">Faltante antes</th><th class="num">Faltante después</th></tr>
		<?php foreach ($report['changedArticles'] as $row) { ?>
		<tr><td><?php echo $h($row['code'].' - '.$row['description']); ?></td>
			<td class="num"><?php echo $n($row['availableBefore']); ?></td><td class="num"><?php echo $n($row['availableAfter']); ?></td>
			<td class="num"><?php echo $n($row['outOfStockBefore']); ?></td><td class="num"><?php echo $n($row['outOfStockAfter']); ?></td></tr>
		<?php } ?>
	</table>
<?php } ?>

<h2>Traslados de stock</h2>
<?php if (count($report['transfers']) == 0) { ?>
	<p>No había stock disponible para trasladar.</p>
<?php } else { ?>
	<table>
		<tr><th>Desde</th><th class="num">Artículos</th><th class="num">Unidades</th><th class="num">Valor</th><th class="num">Lotes con datos incompletos</th><th class="num">Lotes sin precio</th></tr>
		<?php foreach ($report['transfers'] as $row) { ?>
		<tr><td><?php echo $wh($row['fromWarehouseId']); ?></td>
			<td class="num"><?php echo (int)$row['articles']; ?></td><td class="num"><?php echo $n($row['quantity']); ?></td>
			<td class="num"><?php echo $n($row['amount']); ?></td>
			<td class="num"><?php echo (int)$row['incompleteLots']; ?></td><td class="num"><?php echo (int)$row['withoutPriceLots']; ?></td></tr>
		<?php } ?>
	</table>
<?php } ?>

<h2>Pedidos divididos</h2>
<?php if (count($report['splitOrders']) == 0) { ?>
	<p>Ninguno.</p>
<?php } else { ?>
	<table>
		<tr><th>Pedido original</th><th>Pedido nuevo</th><th>Estado</th><th>Depósito original</th><th class="num">Unidades trasladadas</th></tr>
		<?php foreach ($report['splitOrders'] as $row) { ?>
		<tr><td><?php echo (int)$row['orderId']; ?></td><td><?php echo (int)$row['newOrderId']; ?></td><td><?php echo $h($row['stateDescription']); ?></td>
			<td><?php echo $wh($row['fromWarehouseId']); ?></td><td class="num"><?php echo $n($row['quantity']); ?></td></tr>
		<?php } ?>
	</table>
	<p>Ítems cancelados en los pedidos originales (motivo "Por unificación de stock"):</p>
	<table>
		<tr><th>Pedido</th><th>Ítem</th><th>Artículo</th><th class="num">Unidades</th></tr>
		<?php foreach ($report['canceledItems'] as $row) { ?>
		<tr><td><?php echo (int)$row['orderId']; ?></td><td><?php echo (int)$row['detailOrderId']; ?></td>
			<td><?php echo $h($row['code'].' - '.$row['description']); ?></td><td class="num"><?php echo $n($row['quantity']); ?></td></tr>
		<?php } ?>
	</table>
<?php } ?>

<h2>Pedidos movidos completos al principal</h2>
<?php if (count($report['movedOrders']) == 0) { ?>
	<p>Ninguno.</p>
<?php } else { ?>
	<table>
		<tr><th>Pedido</th><th>Estado</th><th>Depósito original</th></tr>
		<?php foreach ($report['movedOrders'] as $row) { ?>
		<tr><td><?php echo (int)$row['orderId']; ?></td><td><?php echo $h($row['stateDescription']); ?></td><td><?php echo $wh($row['fromWarehouseId']); ?></td></tr>
		<?php } ?>
	</table>
<?php } ?>

<h2>Empresas</h2>
<table>
	<tr><th>Empresa</th><th>Depósito anterior</th><th>Depósito nuevo</th></tr>
	<?php foreach ($report['companies'] as $row) { ?>
	<tr><td><?php echo $h($row['companyDescription']); ?></td><td><?php echo $wh($row['fromWarehouseId']); ?></td><td><?php echo $wh($row['toWarehouseId']); ?></td></tr>
	<?php } ?>
</table>

<h2>Artículos con stock en el principal sin ubicación cargada</h2>
<?php if (count($report['withoutLocation']) == 0) { ?>
	<p>Ninguno.</p>
<?php } else { ?>
	<p class="muted">Cargar pasillo y estante desde la ficha del artículo.</p>
	<table>
		<tr><th>Artículo</th><th class="num">Stock físico</th></tr>
		<?php foreach ($report['withoutLocation'] as $row) { ?>
		<tr><td><?php echo $h($row['code'].' - '.$row['description']); ?></td><td class="num"><?php echo $n($row['physical']); ?></td></tr>
		<?php } ?>
	</table>
<?php } ?>

<?php if ($simulation && $result['ok'] && $check['ok']) { ?>
	<p class="noprint" style="margin-top:32px;">
		<a class="btn" href="<?php echo base_url(); ?>unification/run/1"
		   onclick="return confirm('Se va a ejecutar la unificación de stock de forma REAL. ¿Hiciste el backup de la base y los usuarios están fuera del sistema?');">Ejecutar unificación</a>
	</p>
<?php } ?>

<?php } ?>
</body>
</html>
