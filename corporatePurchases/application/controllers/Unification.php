<?php
/**
* Controlador Unification
*
* Unificacion de stock en el Deposito Principal.
*
*   unification              -> corridas anteriores y accesos
*   unification/run          -> SIMULACION: hace todo, muestra el informe y lo deshace
*   unification/run/1        -> EJECUCION real
*   unification/report/{id}  -> informe de una ejecucion real anterior
*   unification/export/{id}  -> informe de una ejecucion real en Excel
*   unification/export       -> vuelve a simular y exporta el informe de la simulacion en Excel
*
* Requiere estar logueado con permisos Orders/InsertByAny, Orders/AssignManager y StockMovements/Insert.
* Se recomienda correrlo con un usuario propio ("Unificación de stock") para identificarlo en el historial.
*/

defined('BASEPATH') OR exit('No direct script access allowed');

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class Unification extends CI_Controller {

	//Deposito y empresa principales (la empresa es la que figura en los ingresos al principal)
	const PRINCIPAL_WAREHOUSE_ID = 5;
	const PRINCIPAL_COMPANY_ID = 1;

	public function __construct() {
		parent::__construct();

		if (!$this->session->userdata('userLoggedIn') ||
		    !$this->my_application->hasPermission("Orders","InsertByAny") ||
		    !$this->my_application->hasPermission("Orders","AssignManager") ||
		    !$this->my_application->hasPermission("StockMovements","Insert")) {
			show_error("No tiene permisos para ejecutar la unificación de stock (requiere Orders/InsertByAny, Orders/AssignManager y StockMovements/Insert).", 403);
		}

		$this->load->model('unification_model','unification');
	}

	function index() {
		$contentData['runs'] = $this->unification->getRuns();
		$contentData['principalWarehouseId'] = self::PRINCIPAL_WAREHOUSE_ID;
		$contentData['principalCompanyId'] = self::PRINCIPAL_COMPANY_ID;
		$contentData['principalNames'] = $this->unification->getPrincipalNames(self::PRINCIPAL_WAREHOUSE_ID, self::PRINCIPAL_COMPANY_ID);
		$this->load->view('unification/unification_index_view',$contentData);
	}

	function run($execute=0) {
		$execute = ((int)$execute == 1);
		$execute = false;

		@set_time_limit(0);
		@ini_set('memory_limit','1024M');
		//Si se cierra el navegador durante una ejecucion real, el proceso termina igual
		ignore_user_abort(true);

		$result = $this->unification->run(self::PRINCIPAL_WAREHOUSE_ID, self::PRINCIPAL_COMPANY_ID, !$execute);

		$contentData['result'] = $result;
		$contentData['report'] = $result['report'];
		$contentData['simulation'] = !$execute;
		$this->load->view('unification/unification_report_view',$contentData);
	}

	function report($runId=-1) {
		$report = $this->unification->getReport((int)$runId);
		if ($report == NULL) show_404();

		$contentData['result'] = array('ok'=>true, 'simulation'=>false, 'errors'=>array(), 'warnings'=>array(), 'report'=>$report);
		$contentData['report'] = $report;
		$contentData['simulation'] = false;
		$this->load->view('unification/unification_report_view',$contentData);
	}

	//Exporta el informe a Excel. Con runId de una corrida real usa lo guardado; sin runId vuelve a simular.
	function export($runId=0) {
		$runId = (int)$runId;
		@set_time_limit(0);
		@ini_set('memory_limit','1024M');

		if ($runId > 0) {
			$report = $this->unification->getReport($runId);
			if ($report == NULL) show_404();
			$result = array('ok'=>true, 'errors'=>array(), 'warnings'=>$report['warnings']);
			$simulation = false;
		} else {
			$result = $this->unification->run(self::PRINCIPAL_WAREHOUSE_ID, self::PRINCIPAL_COMPANY_ID, true);
			$report = $result['report'];
			$simulation = true;
		}

		$spreadsheet = new Spreadsheet();
		$spreadsheet->removeSheetByIndex(0);
		$this->_excelSummarySheet($spreadsheet, $result, $report, $simulation);

		if (!empty($report)) {
			$w = $report['warehouseNames'];
			$wh = function($id) use ($w) { return (isset($w[(int)$id]) ? $w[(int)$id] : 'id '.(int)$id); };
			$article = function($row) { return $row['code'].' - '.$row['description']; };

			$rows = array();
			foreach ($report['companyCoverage'] as $r) $rows[] = array($r['originCompanyDescription'], $r['orderCompanyDescription'], (float)$r['quantity'], (float)$r['amount']);
			$this->_excelSheet($spreadsheet, 'Cobertura empresas', 'Stock de una empresa usado para pedidos de otra',
			                   array('Stock de','Cubrió pedidos de','Unidades','Valor'), $rows, array(2,3));

			$rows = array();
			foreach ($report['reservations'] as $r) $rows[] = array($article($r), (int)$r['orderId'], $r['orderCompanyDescription'], $wh($r['fromWarehouseId']),
			                                                        (float)$r['quantity'], (float)$r['unitPrice'], (float)$r['quantity'] * (float)$r['unitPrice']);
			$this->_excelSheet($spreadsheet, 'Reservas', 'Stock que pasó a cubrir faltantes (por qué baja el disponible)',
			                   array('Artículo','Pedido','Empresa del pedido','Stock del depósito','Unidades','Precio','Valor'), $rows, array(4,5,6));

			$rows = array();
			foreach ($report['changedArticles'] as $r) $rows[] = array($article($r), (float)$r['availableBefore'], (float)$r['availableAfter'], (float)$r['outOfStockBefore'], (float)$r['outOfStockAfter']);
			$this->_excelSheet($spreadsheet, 'Artículos que cambiaron', 'Artículos cuyo disponible general cambió (suma de todos los depósitos)',
			                   array('Artículo','Disponible antes','Disponible después','Faltante antes','Faltante después'), $rows, array(1,2,3,4));

			$rows = array();
			foreach ($report['transferLots'] as $r) $rows[] = array($wh($r['fromWarehouseId']), $r['originCompanyDescription'], $article($r),
			                                                        ($r['lotType'] == 'sm' ? 'Movimiento' : 'Factura'), (int)$r['lotId'],
			                                                        (int)$r['stockMovementOutId'], (int)$r['stockMovementInId'],
			                                                        (float)$r['quantity'], (float)$r['unitPrice'], (float)$r['quantity'] * (float)$r['unitPrice'],
			                                                        ($r['observation'] == 'incompleteData' ? 'Sí' : ''));
			$this->_excelSheet($spreadsheet, 'Lotes trasladados', 'Detalle de cada lote trasladado al depósito principal',
			                   array('Desde','Empresa origen','Artículo','Lote de','Nro lote','Salida','Ingreso','Unidades','Precio','Valor','Datos incompletos'), $rows, array(7,8,9));

			$rows = array();
			foreach ($report['splitOrders'] as $r) $rows[] = array((int)$r['orderId'], (int)$r['newOrderId'], $r['stateDescription'], $wh($r['fromWarehouseId']), (float)$r['quantity']);
			$this->_excelSheet($spreadsheet, 'Pedidos divididos', 'Pedidos divididos: el faltante pasó a un pedido nuevo en el principal',
			                   array('Pedido original','Pedido nuevo','Estado','Depósito original','Unidades trasladadas'), $rows, array(4));

			$rows = array();
			foreach ($report['canceledItems'] as $r) $rows[] = array((int)$r['orderId'], (int)$r['detailOrderId'], $article($r), (float)$r['quantity']);
			$this->_excelSheet($spreadsheet, 'Ítems cancelados', 'Ítems cancelados en los pedidos originales (motivo "Por unificación de stock")',
			                   array('Pedido','Ítem','Artículo','Unidades'), $rows, array(3));

			$rows = array();
			foreach ($report['movedOrders'] as $r) $rows[] = array((int)$r['orderId'], $r['stateDescription'], $wh($r['fromWarehouseId']));
			$this->_excelSheet($spreadsheet, 'Pedidos movidos', 'Pedidos movidos completos al principal',
			                   array('Pedido','Estado','Depósito original'), $rows, array());

			$rows = array();
			foreach ($report['companies'] as $r) $rows[] = array($r['companyDescription'], $wh($r['fromWarehouseId']), $wh($r['toWarehouseId']));
			$this->_excelSheet($spreadsheet, 'Empresas', 'Empresas que pasaron al depósito principal',
			                   array('Empresa','Depósito anterior','Depósito nuevo'), $rows, array());

			$rows = array();
			foreach ($report['withoutLocation'] as $r) $rows[] = array($article($r), (float)$r['physical']);
			$this->_excelSheet($spreadsheet, 'Sin ubicación', 'Artículos con stock en el principal sin ubicación cargada',
			                   array('Artículo','Stock físico'), $rows, array(1));
		}

		$spreadsheet->setActiveSheetIndex(0);
		$filename = 'unificacion_stock_'.($simulation ? 'simulacion_'.date('Ymd_His') : 'corrida_'.$runId).'.xlsx';

		header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
		header('Content-Disposition: attachment; filename="'.$filename.'"');
		header('Cache-Control: max-age=0');
		$writer = new Xlsx($spreadsheet);
		$writer->save('php://output');
		exit;
	}

	function _excelSummarySheet($spreadsheet, $result, $report, $simulation) {
		$sheet = $spreadsheet->createSheet();
		$sheet->setTitle('Resumen');
		$bold = array('font'=>array('bold'=>true));
		$row = 1;
		$sheet->setCellValue('A'.$row, 'UNIFICACIÓN DE STOCK EN DEPÓSITO PRINCIPAL'.($simulation ? ' - SIMULACIÓN' : ''));
		$sheet->getStyle('A'.$row)->applyFromArray(array('font'=>array('bold'=>true,'size'=>16)));

		if ($simulation) {
			$row++;
			$sheet->setCellValue('A'.$row, 'Simulación: se hizo todo el proceso y se deshizo. No se modificó nada.');
		}

		if (count($result['errors']) > 0) {
			$row += 2;
			$sheet->setCellValue('A'.$row, 'No se pudo completar el proceso. No se modificó nada.');
			$sheet->getStyle('A'.$row)->applyFromArray(array('font'=>array('bold'=>true,'color'=>array('rgb'=>'C01C28'))));
			foreach ($result['errors'] as $error) {
				foreach (explode("\n", str_replace(array('<br>','<br/>','<br />'), "\n", $error)) as $line) {
					$row++;
					$this->_excelCell($sheet, 'A'.$row, html_entity_decode(strip_tags($line), ENT_QUOTES, 'UTF-8'));
				}
			}
		}

		if (!empty($report)) {
			$run = $report['run'];
			$row += 2;
			$info = array(array('Corrida', ($simulation ? 'Simulación' : (int)$run['id'])),
			              array('Inicio', $run['startDate']),
			              array('Fin', $run['endDate']),
			              array('Depósito principal', (int)$run['principalWarehouseId'].' - '.$report['principalNames']['warehouse']),
			              array('Empresa principal', (int)$run['principalCompanyId'].' - '.$report['principalNames']['company']));
			foreach ($info as $line) {
				$sheet->setCellValue('A'.$row, $line[0]);
				$this->_excelCell($sheet, 'B'.$row, $line[1]);
				$sheet->getStyle('A'.$row)->applyFromArray($bold);
				$row++;
			}

			$summary = $report['summary'];
			$count = function($action) use ($summary) { return (isset($summary[$action]) ? (int)$summary[$action]['records'] : 0); };
			$qty = function($action) use ($summary) { return (isset($summary[$action]) ? (float)$summary[$action]['quantity'] : 0); };

			$row++;
			$row = $this->_excelTable($sheet, $row, array('Concepto','Registros','Unidades'), array(
				array('Empresas que pasaron al depósito principal', $count('COMPANY_WAREHOUSE'), ''),
				array('Pedidos movidos completos al principal', $count('ORDER_MOVED'), ''),
				array('Pedidos divididos (pedido nuevo con sus faltantes)', $count('ORDER_CREATED'), ''),
				array('Ítems con faltante cancelado en el pedido original', $count('ITEM_CANCELED'), $qty('ITEM_CANCELED')),
				array('Lotes trasladados al principal', $count('TRANSFER_LOT'), $qty('TRANSFER_LOT')),
				array('Reservas creadas para cubrir faltantes', $count('RESERVATION'), $qty('RESERVATION'))), array(2));

			$row++;
			$sheet->setCellValue('A'.$row, 'Stock antes y después (solo artículos que manejan stock; disponible = físico - reservado pendiente de entregar)');
			$sheet->getStyle('A'.$row)->applyFromArray($bold);
			$row++;
			$empty = array('physical'=>0,'reserved'=>0,'available'=>0,'outOfStock'=>0);
			$rows = array();
			foreach ($report['totalsByWarehouse'] as $warehouseId => $moments) {
				$b = (isset($moments['BEFORE']) ? $moments['BEFORE'] : $empty);
				$a = (isset($moments['AFTER']) ? $moments['AFTER'] : $empty);
				$name = (isset($report['warehouseNames'][(int)$warehouseId]) ? $report['warehouseNames'][(int)$warehouseId] : 'id '.(int)$warehouseId);
				$rows[] = array($name, (float)$b['physical'], (float)$a['physical'], (float)$b['reserved'], (float)$a['reserved'],
				                (float)$b['available'], (float)$a['available'], (float)$b['outOfStock'], (float)$a['outOfStock']);
			}
			$t = $report['totals'];
			$rows[] = array('Total', $t['BEFORE']['physical'], $t['AFTER']['physical'], $t['BEFORE']['reserved'], $t['AFTER']['reserved'],
			                $t['BEFORE']['available'], $t['AFTER']['available'], $t['BEFORE']['outOfStock'], $t['AFTER']['outOfStock']);
			$row = $this->_excelTable($sheet, $row, array('Depósito','Físico antes','Físico después','Reservado antes','Reservado después',
			                                              'Disponible antes','Disponible después','Faltante antes','Faltante después'), $rows, array(1,2,3,4,5,6,7,8));
			$sheet->getStyle('A'.($row-1).':I'.($row-1))->applyFromArray($bold);

			$check = $report['check'];
			$row++;
			$row = $this->_excelTable($sheet, $row, array('Control','Valor'), array(
				array('Disponible total antes', (float)$check['availableBefore']),
				array('Reservado durante la unificación', (float)$check['reservedDuringRun']),
				array('Disponible antes - reservado', (float)$check['availableBefore'] - (float)$check['reservedDuringRun']),
				array('Disponible total después', (float)$check['availableAfter']),
				array('Resultado', ($check['ok'] ? 'Cierra' : 'NO CIERRA'))), array(1));
		}

		if (count($result['warnings']) > 0) {
			$row++;
			$sheet->setCellValue('A'.$row, 'Advertencias');
			$sheet->getStyle('A'.$row)->applyFromArray($bold);
			foreach ($result['warnings'] as $warning) {
				$row++;
				$this->_excelCell($sheet, 'A'.$row, $warning);
			}
		}

		$sheet->getColumnDimension('A')->setWidth(55);
		for ($i = 2; $i <= 9; $i++) $sheet->getColumnDimension(getLetterOfExcelColumn($i))->setWidth(18);
	}

	//Hoja con titulo y una tabla
	function _excelSheet($spreadsheet, $title, $heading, $headers, $rows, $numericColumns) {
		$sheet = $spreadsheet->createSheet();
		$sheet->setTitle(mb_substr($title, 0, 31));
		$sheet->setCellValue('A1', $heading);
		$sheet->getStyle('A1')->applyFromArray(array('font'=>array('bold'=>true,'size'=>13)));
		if (count($rows) == 0) {
			$sheet->setCellValue('A3', 'Ninguno.');
		} else {
			$this->_excelTable($sheet, 3, $headers, $rows, $numericColumns);
			$sheet->setAutoFilter('A3:'.getLetterOfExcelColumn(count($headers)).(3 + count($rows)));
			$sheet->freezePane('A4');
		}
		for ($i = 1; $i <= count($headers); $i++) $sheet->getColumnDimension(getLetterOfExcelColumn($i))->setAutoSize(true);
	}

	//Escribe encabezado + filas desde $row; las columnas de $numericColumns (base 0) llevan formato numerico. Devuelve la fila siguiente.
	function _excelTable($sheet, $row, $headers, $rows, $numericColumns) {
		$last = getLetterOfExcelColumn(count($headers));
		for ($i = 0; $i < count($headers); $i++) $this->_excelCell($sheet, getLetterOfExcelColumn($i + 1).$row, $headers[$i]);
		$sheet->getStyle('A'.$row.':'.$last.$row)->applyFromArray(array(
			'font'=>array('bold'=>true),
			'fill'=>array('fillType'=>\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID, 'startColor'=>array('rgb'=>'F0EFEC'))));
		$first = $row + 1;
		foreach ($rows as $data) {
			$row++;
			$col = 0;
			foreach ($data as $value) {
				$col++;
				$this->_excelCell($sheet, getLetterOfExcelColumn($col).$row, $value);
			}
		}
		if (count($rows) > 0) {
			foreach ($numericColumns as $col) {
				$letter = getLetterOfExcelColumn($col + 1);
				$sheet->getStyle($letter.$first.':'.$letter.$row)->getNumberFormat()->setFormatCode('#,##0.00');
			}
		}
		return $row + 1;
	}

	//Numeros como numero; todo lo demas como texto (no convierte codigos ni interpreta formulas)
	function _excelCell($sheet, $cell, $value) {
		if (is_int($value) || is_float($value)) {
			$sheet->setCellValue($cell, $value);
		} else {
			$sheet->setCellValueExplicit($cell, (string)$value, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
		}
	}
}
