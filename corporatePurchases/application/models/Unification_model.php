<?php
/**
* Modelo Unification
*
* Unificacion de stock en un Deposito Principal.
*
* Pasos (todos dentro de una unica transaccion; en simulacion se deshace al final):
*  1. Controles previos (si alguno falla, no se hace nada).
*  2. Foto inicial del stock por articulo y deposito.
*  3. Todas las empresas pasan a tener el Deposito Principal como deposito.
*  4. Pedidos sin nada reservado ni entregado: se mueven completos al principal.
*  5. Pedidos con parte reservada/entregada y parte faltante: se cancela el faltante en el
*     original y se crea un unico pedido nuevo en el principal con esos faltantes.
*  6. Traslado del stock disponible de cada deposito original al principal
*     (Salida + Ingreso de Stock marcados system = 1, una entrada por lote con su precio).
*  7. Se cubren los faltantes del principal con el stock disponible (updatePendingStock).
*  8. Foto final y registro de cada reserva creada.
*
* Todo movimiento se hace con los mismos metodos que usa el sistema desde las pantallas.
*/

defined('BASEPATH') OR exit('No direct script access allowed');

class Unification_model extends CI_Model{

	private $company_db;

	//Estados en los que un pedido no reserva ni cuenta faltante (mismo criterio que getStockArticle)
	const INACTIVE_STATES = "'ARM','CAN','FIN','NOTAUT','SUS','TOAUT'";
	//Estados de pedidos cerrados, que no se tocan
	const CLOSED_STATES = "'CAN','FIN','NOTAUT'";

	const OBSERVATION_MOVED = "Por unificación de stock. Pedido trasladado de %s a %s.";
	const OBSERVATION_NEW = "Por unificación de stock. Pedido original Nro %s";
	const OBSERVATION_ORIGINAL = "Por unificación de stock. Faltantes trasladados al pedido Nro %s";
	const CANCEL_REASON = "Por unificación de stock";

	private $runId = 0;
	private $principalWarehouseId = 0;
	private $principalCompanyId = 0;
	private $warehouseNames = array();
	private $originCompanies = array();
	private $warnings = array();

	public function __construct() {
		parent::__construct();

		$this->company_db = getSharedCompanyDb();

		$this->load->model('orders_model','orders');
		$this->load->model('articles_model','articles');
		$this->load->model('stockMovements_model','stockMovements');
		$this->load->model('warehouses_model','warehouses');
	}

	/*
	 * Ejecuta el proceso. $simulation = true hace todo y al final lo deshace.
	 * Devuelve array('ok'=>bool, 'simulation'=>bool, 'errors'=>array, 'warnings'=>array, 'report'=>array|null)
	 */
	function run($principalWarehouseId=-1, $principalCompanyId=-1, $simulation=true) {
		$this->principalWarehouseId = (int)$principalWarehouseId;
		$this->principalCompanyId = (int)$principalCompanyId;
		$this->warnings = array();
		$this->runId = 0;

		$result = array('ok'=>false, 'simulation'=>(bool)$simulation, 'errors'=>array(), 'warnings'=>array(), 'report'=>NULL);

		$this->_loadWarehouseNames();

		//Una sola corrida a la vez (evita que una recarga de la pagina la ejecute dos veces)
		$query = $this->company_db->query("SELECT GET_LOCK('stockUnification', 0) AS locked");
		if ((int)$query->row()->locked != 1) {
			$result['errors'][] = "Ya hay una unificación en curso. Esperá a que termine.";
			return $result;
		}

		$errors = $this->checkPrerequisites();
		$result['warnings'] = $this->warnings;
		if (count($errors) > 0) {
			$result['errors'] = $errors;
			$this->company_db->query("SELECT RELEASE_LOCK('stockUnification')");
			return $result;
		}

		//Durante el proceso: sin mails ni notificaciones, y sin reservar al crear pedidos en AUT
		//(la reserva la hace updatePendingStock por orden de fecha maxima, para todos los pedidos por igual)
		$this->orders->skipNotifications = true;
		$this->orders->deferStockReservation = true;

		$startDate = getCurrentDate();

		$this->company_db->trans_begin();

		try {
			$this->company_db->set('startDate',$startDate);
			$this->company_db->set('userId',$this->session->userdata('userId'));
			$this->company_db->set('principalWarehouseId',$this->principalWarehouseId);
			$this->company_db->set('principalCompanyId',$this->principalCompanyId);
			$this->company_db->set('status','RUNNING');
			$this->company_db->insert('stockUnificationRuns');
			$this->runId = (int)$this->company_db->insert_id();
			$this->_checkDbError('alta de la corrida');

			$query = $this->company_db->query("SELECT IFNULL(MAX(id),0) AS maxId FROM stocksByOrder");
			$maxStocksByOrderId = (int)$query->row()->maxId;

			$this->_takeSnapshot('BEFORE');
			$this->_loadOriginCompanies();

			$this->_stepCompanies();
			$this->_stepMoveOrders();
			$this->_stepSplitOrders();
			$this->_stepTransfers();
			$this->_stepCoverPendingStock();

			$this->_takeSnapshot('AFTER');
			$this->_logReservations($maxStocksByOrderId);

			foreach ($this->warnings as $warning) {
				$this->_log(array('action'=>'WARNING','observation'=>$warning));
			}

			$this->company_db->set('endDate',getCurrentDate());
			$this->company_db->set('status',($simulation?'SIMULATION':'OK'));
			$this->company_db->where('id',$this->runId);
			$this->company_db->update('stockUnificationRuns');
			$this->_checkDbError('cierre de la corrida');

			if ($this->company_db->trans_status() === FALSE) {
				throw new Exception('La base de datos informó un error durante el proceso.');
			}

			//El informe se arma con los datos de la transaccion, antes de confirmar o deshacer
			$result['report'] = $this->getReport($this->runId);

			if ($simulation) {
				$this->company_db->trans_rollback();
			} else {
				$this->company_db->trans_commit();
			}

			$result['ok'] = true;
		} catch (Exception $e) {
			$this->company_db->trans_rollback();

			$result['errors'][] = $e->getMessage();

			//En una ejecucion real fallida queda registrado el intento (fuera de la transaccion deshecha)
			if (!$simulation) {
				$this->company_db->set('startDate',$startDate);
				$this->company_db->set('endDate',getCurrentDate());
				$this->company_db->set('userId',$this->session->userdata('userId'));
				$this->company_db->set('principalWarehouseId',$this->principalWarehouseId);
				$this->company_db->set('principalCompanyId',$this->principalCompanyId);
				$this->company_db->set('status','ERROR');
				$this->company_db->set('message',mb_substr($e->getMessage(),0,1000));
				$this->company_db->insert('stockUnificationRuns');
			}
		}

		$this->orders->skipNotifications = false;
		$this->orders->deferStockReservation = false;

		$this->company_db->query("SELECT RELEASE_LOCK('stockUnification')");

		$result['warnings'] = $this->warnings;

		return $result;
	}

	/*
	 * Controles previos. Devuelve la lista de errores que impiden ejecutar.
	 * Las advertencias (que no impiden) quedan en $this->warnings.
	 */
	function checkPrerequisites() {
		$errors = array();
		$P = $this->principalWarehouseId;

		//Estructura
		$query = $this->company_db->query("SHOW COLUMNS FROM stockMovements LIKE 'system'");
		if ($query->num_rows() <= 0) $errors[] = "Falta el campo stockMovements.system: hay que correr el script SQL de la unificación.";
		foreach (array('stockUnificationRuns','stockUnificationSnapshots','stockUnificationLog') as $table) {
			$query = $this->company_db->query("SELECT COUNT(*) AS total FROM information_schema.tables
			                                   WHERE table_schema = DATABASE() AND LOWER(table_name) = ".$this->company_db->escape(strtolower($table)));
			if ((int)$query->row()->total <= 0) $errors[] = "Falta la tabla ".$table.": hay que correr el script SQL de la unificación.";
		}
		if (!$this->company_db->trans_enabled) {
			$errors[] = "Las transacciones están deshabilitadas en la configuración de la base (trans_enabled): sin ellas el proceso no se puede deshacer si falla.";
		}
		if (count($errors) > 0) return $errors;

		//Parametros
		if ($P <= 0 || !isset($this->warehouseNames[$P])) $errors[] = "El depósito principal (id ".$P.") no existe.";
		$query = $this->company_db->query("SELECT id FROM companies WHERE deleted = 0 AND id = ".(int)$this->principalCompanyId);
		if ($query->num_rows() <= 0) $errors[] = "La empresa principal (id ".(int)$this->principalCompanyId.") no existe.";
		if ((int)$this->config->item('inputStockMovementTypeId') <= 0 || (int)$this->config->item('outputStockMovementTypeId') <= 0) {
			$errors[] = "No están configurados los tipos de movimiento de entrada y salida (inputStockMovementTypeId / outputStockMovementTypeId).";
		}
		if (count($errors) > 0) return $errors;

		//Stock libre de los lotes distinto del disponible calculado (articulos que manejan stock)
		$freeErrors = $this->stockMovements->getFreeQuantityErrorStock();
		if (!empty($freeErrors)) {
			$affectsStock = $this->_getAffectsStockArticleIds();
			$lines = array();
			foreach ($freeErrors as $row) {
				if (!isset($affectsStock[(int)$row['articleId']])) continue;
				$lines[] = htmlspecialchars($row['warehouseDescription']." - ".$row['articleCode']." ".$row['articleDescription'],ENT_QUOTES,'UTF-8').": disponible ".(float)$row['available'].", libre en lotes ".(float)$row['freeQuantity'];
			}
			if (count($lines) > 0) {
				$errors[] = "Hay ".count($lines)." artículo(s) con diferencia entre el stock libre de los lotes y el disponible. Corregirlos antes de unificar:<br>".implode("<br>",array_slice($lines,0,50)).(count($lines) > 50?"<br>...":"");
			}
		}

		//Pedidos suspendidos con stock reservado o entregado en depositos originales
		$sql = "SELECT DISTINCT orders.id
		        FROM orders INNER JOIN detailsByOrder ON detailsByOrder.orderId = orders.id
		        WHERE orders.deleted = 0 AND detailsByOrder.deleted = 0 AND orders.stateId = 'SUS'
		              AND orders.warehouseId <> ".$P." AND detailsByOrder.affectsStock = 1 AND detailsByOrder.readyQuantity > 0";
		$query = $this->company_db->query($sql);
		if ($query->num_rows() > 0) {
			$ids = array();
			foreach ($query->result_array() as $row) $ids[] = $row['id'];
			$errors[] = "Hay pedidos suspendidos con stock reservado o entregado en depósitos originales: ".implode(", ",$ids).".";
		}

		//Faltantes presupuestados en pedidos que se dividen
		$sql = "SELECT DISTINCT orders.id
		        FROM detailsByBudget
		        INNER JOIN budgets ON budgets.id = detailsByBudget.budgetId
		        INNER JOIN detailsByOrder ON detailsByOrder.id = detailsByBudget.detailOrderId
		        INNER JOIN orders ON orders.id = detailsByOrder.orderId
		        WHERE detailsByBudget.deleted = 0 AND budgets.deleted = 0 AND detailsByOrder.deleted = 0 AND orders.deleted = 0
		              AND orders.warehouseId <> ".$P."
		              AND NOT orders.stateId IN (".self::INACTIVE_STATES.")
		              AND detailsByOrder.affectsStock = 1 AND detailsByOrder.quantity - detailsByOrder.readyQuantity > 0
		              AND detailsByOrder.articleId IN (SELECT articles.id FROM articles WHERE articles.deleted = 0)
		              AND EXISTS (SELECT d2.id FROM detailsByOrder d2
		                          WHERE d2.orderId = orders.id AND d2.deleted = 0 AND d2.affectsStock = 1 AND d2.readyQuantity > 0)";
		$query = $this->company_db->query($sql);
		if ($query->num_rows() > 0) {
			$ids = array();
			foreach ($query->result_array() as $row) $ids[] = $row['id'];
			$errors[] = "Hay pedidos a dividir con faltantes presupuestados (se perdería el vínculo con el presupuesto): ".implode(", ",$ids).".";
		}

		//Renglones de remito vigentes cuyo remito esta borrado: el sistema (getStockArticle) los descuenta y el
		//proceso no, por lo que el traslado no cerraria. Hay que corregirlos antes.
		$sql = "SELECT detailsByDeliveryNotes.deliveryNoteId, deliveryNotes.orderId, COUNT(*) AS items
		        FROM detailsByDeliveryNotes INNER JOIN deliveryNotes ON detailsByDeliveryNotes.deliveryNoteId = deliveryNotes.id
		        WHERE detailsByDeliveryNotes.deleted = 0 AND deliveryNotes.deleted = 1
		        GROUP BY detailsByDeliveryNotes.deliveryNoteId, deliveryNotes.orderId
		        ORDER BY detailsByDeliveryNotes.deliveryNoteId";
		$query = $this->company_db->query($sql);
		if ($query->num_rows() > 0) {
			$lines = array();
			foreach ($query->result_array() as $row) $lines[] = "Remito ".(int)$row['deliveryNoteId']." (pedido ".(int)$row['orderId']."): ".(int)$row['items']." renglón(es)";
			$errors[] = "Hay remitos borrados con renglones sin borrar. Corregirlos antes de unificar:<br>".implode("<br>",$lines);
		}

		//Advertencia: servicios con existencias (no se trasladan)
		$query = $this->company_db->query("SELECT COUNT(*) AS total FROM (".$this->_sqlPhysicalStock("families.affectsStock = 0")
		                                   .") AS s WHERE s.physical <> 0");
		$total = (int)$query->row()->total;
		if ($total > 0) {
			$this->warnings[] = "Hay ".$total." artículo(s) que no manejan stock con existencias cargadas. No se trasladan; se pueden poner en cero con stockMovements/resetNonStockArticles.";
		}

		//Advertencia: stock fisico negativo en depositos originales (no se traslada nada de esos articulos).
		//Un renglon por articulo, asi se ve igual en la simulacion y en el informe guardado.
		$sql = "SELECT s.warehouseId, s.articleId, s.physical, articles.code, articles.description
		        FROM (".$this->_sqlPhysicalStock("families.affectsStock = 1").") AS s
		        INNER JOIN articles ON articles.id = s.articleId
		        WHERE s.physical < 0 AND s.warehouseId <> ".$P."
		        ORDER BY s.warehouseId, articles.description";
		$query = $this->company_db->query($sql);
		if ($query->num_rows() > 0) {
			$this->warnings[] = "Hay ".$query->num_rows()." artículo(s) con stock físico negativo en depósitos originales. Quedan como están:";
			foreach ($query->result_array() as $row) {
				$this->warnings[] = "— ".$this->_warehouseName($row['warehouseId']).": Id ".(int)$row['articleId']." - Código ".$row['code']." - ".$row['description']
				                    ." (stock físico ".number_format((float)$row['physical'],2,',','.').")";
			}
		}

		//Advertencia: ya hubo una unificacion real (esta corrida funciona como barrido de lo que quedo)
		$query = $this->company_db->query("SELECT id FROM stockUnificationRuns WHERE status = 'OK'");
		if ($query->num_rows() > 0) {
			$this->warnings[] = "Ya hay una unificación ejecutada. Esta corrida traslada lo que haya quedado en los depósitos originales (barrido).";
		}

		return $errors;
	}

	/* ---------------------------------------------------------------------------------- */
	/* Pasos                                                                              */
	/* ---------------------------------------------------------------------------------- */

	//Todas las empresas pasan a tener el Deposito Principal
	function _stepCompanies() {
		$query = $this->company_db->query("SELECT id, warehouseId FROM companies WHERE deleted = 0 AND warehouseId <> ".$this->principalWarehouseId);
		foreach ($query->result_array() as $company) {
			$this->company_db->set('warehouseId',$this->principalWarehouseId);
			$this->company_db->where('id',(int)$company['id']);
			$this->company_db->update('companies');
			$this->_checkDbError('cambio de depósito de la empresa '.$company['id']);

			$this->_log(array('action'=>'COMPANY_WAREHOUSE',
			                  'companyId'=>$company['id'],
			                  'fromWarehouseId'=>$company['warehouseId'],
			                  'toWarehouseId'=>$this->principalWarehouseId));
		}
	}

	//Pedidos sin nada reservado ni entregado: se mueven completos al principal
	function _stepMoveOrders() {
		$P = $this->principalWarehouseId;
		$sql = "SELECT orders.id, orders.warehouseId, orders.stateId
		        FROM orders
		        WHERE orders.deleted = 0 AND orders.warehouseId <> ".$P."
		              AND NOT orders.stateId IN (".self::CLOSED_STATES.")
		              AND NOT EXISTS (SELECT detailsByOrder.id FROM detailsByOrder
		                              WHERE detailsByOrder.orderId = orders.id AND detailsByOrder.deleted = 0
		                                    AND detailsByOrder.affectsStock = 1 AND detailsByOrder.readyQuantity > 0)
		              AND NOT EXISTS (SELECT stocksByOrder.id FROM stocksByOrder
		                              WHERE stocksByOrder.orderId = orders.id AND stocksByOrder.deleted = 0)
		        ORDER BY orders.id";
		$query = $this->company_db->query($sql);
		foreach ($query->result_array() as $order) {
			$this->company_db->set('warehouseId',$P);
			$this->company_db->where('id',(int)$order['id']);
			$this->company_db->update('orders');
			$this->_checkDbError('traslado del pedido '.$order['id']);

			$this->orders->setOrderObservation($order['id'],"U",
				sprintf(self::OBSERVATION_MOVED,$this->_warehouseName($order['warehouseId']),$this->_warehouseName($P)),true);

			$this->_log(array('action'=>'ORDER_MOVED',
			                  'orderId'=>$order['id'],
			                  'fromWarehouseId'=>$order['warehouseId'],
			                  'toWarehouseId'=>$P,
			                  'observation'=>$order['stateId']));
		}
	}

	//Pedidos con parte reservada/entregada y parte faltante: cancelar faltante y crear pedido nuevo
	function _stepSplitOrders() {
		$P = $this->principalWarehouseId;
		$sql = "SELECT orders.*
		        FROM orders
		        WHERE orders.deleted = 0 AND orders.warehouseId <> ".$P."
		              AND NOT orders.stateId IN (".self::INACTIVE_STATES.")
		              AND EXISTS (SELECT d1.id FROM detailsByOrder d1
		                          WHERE d1.orderId = orders.id AND d1.deleted = 0 AND d1.affectsStock = 1 AND d1.readyQuantity > 0)
		              AND EXISTS (SELECT d2.id FROM detailsByOrder d2 INNER JOIN articles a2 ON a2.id = d2.articleId
		                          WHERE d2.orderId = orders.id AND d2.deleted = 0 AND a2.deleted = 0 AND d2.affectsStock = 1 AND d2.quantity - d2.readyQuantity > 0)
		        ORDER BY orders.id";
		$query = $this->company_db->query($sql);
		$orders = $query->result_array();

		foreach ($orders as $order) {
			$orderId = (int)$order['id'];

			$sql = "SELECT detailsByOrder.id, detailsByOrder.articleId, detailsByOrder.code, detailsByOrder.description, detailsByOrder.unitPrice,
			               detailsByOrder.quantity, detailsByOrder.readyQuantity, (detailsByOrder.quantity - detailsByOrder.readyQuantity) AS shortage
			        FROM detailsByOrder INNER JOIN articles ON articles.id = detailsByOrder.articleId
			        WHERE detailsByOrder.deleted = 0 AND articles.deleted = 0 AND detailsByOrder.orderId = ".$orderId."
			              AND detailsByOrder.affectsStock = 1 AND detailsByOrder.quantity - detailsByOrder.readyQuantity > 0
			        ORDER BY detailsByOrder.id";
			$query = $this->company_db->query($sql);
			$items = $query->result_array();

			//1. Cancelar las unidades faltantes en el pedido original (como "Cancelar ítem" desde la pantalla)
			$newDetails = array();
			foreach ($items as $item) {
				$shortage = (float)$item['shortage'];
				$response = $this->orders->cancelItemOrder($orderId,$item['id'],$shortage,self::CANCEL_REASON);
				if (!isset($response['code']) || $response['code'] != 'OK') {
					throw new Exception("No se pudo cancelar el faltante del ítem ".$item['id']." del pedido ".$orderId.": ".(isset($response['description'])?$response['description']:''));
				}

				$this->_log(array('action'=>'ITEM_CANCELED',
				                  'orderId'=>$orderId,
				                  'detailOrderId'=>$item['id'],
				                  'articleId'=>$item['articleId'],
				                  'fromWarehouseId'=>$order['warehouseId'],
				                  'quantity'=>$shortage));

				$newDetails[] = array('id'=>0,
				                      'articleId'=>$item['articleId'],
				                      'code'=>$item['code'],
				                      'description'=>$item['description'],
				                      'quantity'=>$shortage,
				                      'unitPrice'=>$item['unitPrice']);
			}

			//2. Crear un unico pedido nuevo con todos los faltantes, en el mismo estado
			$paymentSectors = array();
			$query = $this->company_db->query("SELECT companyId, branchOfficeId, sectorId, percent FROM paymentSectorsByOrder WHERE deleted = 0 AND orderId = ".$orderId." ORDER BY id");
			foreach ($query->result_array() as $paymentSector) {
				$paymentSectors[] = array('id'=>0,
				                          'companyId'=>$paymentSector['companyId'],
				                          'branchOfficeId'=>$paymentSector['branchOfficeId'],
				                          'sectorId'=>$paymentSector['sectorId'],
				                          'percent'=>$paymentSector['percent']);
			}

			$data = array('id'=>0,
			              'originalStateId'=>'',
			              'stateId'=>$order['stateId'],
			              'date'=>getCurrentDate(false),
			              'branchOfficeId'=>$order['branchOfficeId'],
			              'sectorId'=>$order['sectorId'],
			              'priorityId'=>$order['priorityId'],
			              'subpriorityId'=>$order['subpriorityId'],
			              'maximumDays'=>$order['maximumDays'],
			              'subject'=>$order['subject'],
			              'authorizingUserId'=>(float)$order['authorizingUserId'],
			              'managerId'=>(float)$order['managerId'],
			              'submanagerId'=>(float)$order['submanagerId'],
			              'details'=>$newDetails,
			              'paymentSectors'=>$paymentSectors);

			$response = $this->orders->setOrder($data);
			$newOrderId = (isset($response['orderId'])?(int)$response['orderId']:-1);
			if ($newOrderId <= 0) {
				throw new Exception("No se pudo crear el pedido nuevo para los faltantes del pedido ".$orderId.(isset($response['message'])?": ".$response['message']:"."));
			}

			//3. Mismos usuarios y misma fecha maxima que el original (setOrder toma algunos de la sesion)
			$this->company_db->set('userId',$order['userId']);
			$this->company_db->set('authorizingUserId',$order['authorizingUserId']);
			$this->company_db->set('managerId',$order['managerId']);
			$this->company_db->set('submanagerId',$order['submanagerId']);
			$this->company_db->set('maximumDate',$order['maximumDate']);
			$this->company_db->where('id',$newOrderId);
			$this->company_db->update('orders');
			$this->_checkDbError('datos del pedido nuevo '.$newOrderId);

			$query = $this->company_db->query("SELECT warehouseId FROM orders WHERE id = ".$newOrderId);
			if ((int)$query->row()->warehouseId != $this->principalWarehouseId) {
				throw new Exception("El pedido nuevo ".$newOrderId." no quedó asignado al depósito principal.");
			}

			//4. Orden de compra: si el original la tenia, el nuevo tambien (en AUT ya la genera setOrder)
			$query = $this->company_db->query("SELECT id FROM purchasesOrders WHERE orderId = ".$orderId);
			if ($query->num_rows() > 0) $this->orders->_generatePurchaseOrder($newOrderId);

			//5. Observaciones cruzadas
			$this->orders->setOrderObservation($newOrderId,"U",sprintf(self::OBSERVATION_NEW,$orderId),true);
			$this->orders->setOrderObservation($orderId,"U",sprintf(self::OBSERVATION_ORIGINAL,$newOrderId),true);

			$this->_log(array('action'=>'ORDER_CREATED',
			                  'orderId'=>$orderId,
			                  'newOrderId'=>$newOrderId,
			                  'fromWarehouseId'=>$order['warehouseId'],
			                  'toWarehouseId'=>$this->principalWarehouseId,
			                  'quantity'=>array_sum(array_map(function($d){ return (float)$d['quantity']; },$newDetails)),
			                  'observation'=>$order['stateId']));
		}
	}

	//Traslado del stock disponible de cada deposito original al principal
	function _stepTransfers() {
		$P = $this->principalWarehouseId;
		$inputTypeId = $this->config->item('inputStockMovementTypeId');
		$outputTypeId = $this->config->item('outputStockMovementTypeId');

		foreach ($this->warehouseNames as $warehouseId => $warehouseName) {
			if ($warehouseId == $P) continue;

			//Articulos que manejan stock con disponible en el deposito
			$sql = "SELECT articleId FROM (".$this->_sqlAvailableStock().") AS s
			        WHERE s.warehouseId = ".(int)$warehouseId." AND s.available > 0
			        ORDER BY articleId";
			$query = $this->company_db->query($sql);
			$candidates = $query->result_array();
			if (count($candidates) == 0) continue;

			$outDetails = array();
			foreach ($candidates as $candidate) {
				//Mismo calculo que usa discountStockMovement
				$stock = $this->articles->getStockArticle($candidate['articleId'],$warehouseId,true);
				if ((float)$stock['available'] > 0) {
					$outDetails[] = array('id'=>0,
					                      'articleId'=>(int)$candidate['articleId'],
					                      'quantity'=>(float)$stock['available'],
					                      'unitPrice'=>0);
				}
			}
			if (count($outDetails) == 0) continue;

			$companyId = (isset($this->originCompanies[$warehouseId]) && $this->originCompanies[$warehouseId] > 0?$this->originCompanies[$warehouseId]:$this->principalCompanyId);

			//Salida del deposito original
			$ok = $this->stockMovements->setStockMovement(array('id'=>0,
			                                                    'typeId'=>$outputTypeId,
			                                                    'companyId'=>$companyId,
			                                                    'warehouseId'=>$warehouseId,
			                                                    'observation'=>mb_substr("Unificación de stock: traslado a ".$this->_warehouseName($P),0,100),
			                                                    'system'=>1,
			                                                    'details'=>$outDetails));
			$outIds = $this->stockMovements->lastInsertedIds;
			if (!$ok || count($outIds) != count($outDetails)) {
				throw new Exception("No se pudo generar la salida de stock del depósito ".$warehouseName.".");
			}

			//Lotes que consumio cada salida, con su precio y su marca de datos incompletos
			$inDetails = array();
			$inLots = array();
			for ($i=0; $i < count($outIds); $i++) {
				$sql = "SELECT stocksByStockMovement.quantity,
				               IF(stocksByStockMovement.stockMovementId > 0,'sm','bill') AS lotType,
				               IF(stocksByStockMovement.stockMovementId > 0,stocksByStockMovement.stockMovementId,stocksByStockMovement.detailBillId) AS lotId,
				               IF(stocksByStockMovement.stockMovementId > 0,stockMovements.unitPrice,detailsByBill.unitPrice) AS unitPrice,
				               IF(stocksByStockMovement.stockMovementId > 0,IFNULL(stockMovements.incompleteData,0),0) AS incompleteData
				        FROM stocksByStockMovement
				        LEFT JOIN stockMovements ON stocksByStockMovement.stockMovementId > 0 AND stockMovements.id = stocksByStockMovement.stockMovementId
				        LEFT JOIN detailsByBill ON stocksByStockMovement.stockMovementId = 0 AND detailsByBill.id = stocksByStockMovement.detailBillId
				        WHERE stocksByStockMovement.deleted = 0 AND stocksByStockMovement.originId = ".(int)$outIds[$i]."
				              AND ((stocksByStockMovement.stockMovementId > 0 AND stockMovements.deleted = 0) OR
				                   (stocksByStockMovement.stockMovementId = 0 AND detailsByBill.deleted = 0))
				        ORDER BY stocksByStockMovement.id";
				$query = $this->company_db->query($sql);
				$lots = $query->result_array();

				$consumed = 0;
				foreach ($lots as $lot) {
					$consumed += (float)$lot['quantity'];
					$inDetails[] = array('id'=>0,
					                     'articleId'=>$outDetails[$i]['articleId'],
					                     'quantity'=>(float)$lot['quantity'],
					                     'unitPrice'=>(float)$lot['unitPrice'],
					                     'incompleteData'=>(int)$lot['incompleteData']);
					$inLots[] = array('outId'=>$outIds[$i], 'lot'=>$lot);
				}

				if (abs($consumed - $outDetails[$i]['quantity']) > 0.001) {
					throw new Exception("El artículo ".$outDetails[$i]['articleId']." del depósito ".$warehouseName." no tiene lotes libres suficientes (salida ".$outDetails[$i]['quantity'].", lotes ".$consumed.").");
				}
			}

			//Entrada al principal: una linea por lote. Cada entrada llama a updatePendingStock,
			//que reserva para los faltantes del principal por orden de fecha maxima.
			$ok = $this->stockMovements->setStockMovement(array('id'=>0,
			                                                    'typeId'=>$inputTypeId,
			                                                    'companyId'=>$this->principalCompanyId,
			                                                    'warehouseId'=>$P,
			                                                    'observation'=>mb_substr("Unificación de stock: traslado desde ".$warehouseName,0,100),
			                                                    'system'=>1,
			                                                    'details'=>$inDetails));
			$inIds = $this->stockMovements->lastInsertedIds;
			if (!$ok || count($inIds) != count($inDetails)) {
				throw new Exception("No se pudo generar el ingreso de stock al depósito principal desde ".$warehouseName.".");
			}

			for ($i=0; $i < count($inIds); $i++) {
				$this->_log(array('action'=>'TRANSFER_LOT',
				                  'articleId'=>$inDetails[$i]['articleId'],
				                  'fromWarehouseId'=>$warehouseId,
				                  'toWarehouseId'=>$P,
				                  'originCompanyId'=>$companyId,
				                  'companyId'=>$this->principalCompanyId,
				                  'stockMovementOutId'=>$inLots[$i]['outId'],
				                  'stockMovementInId'=>$inIds[$i],
				                  'lotType'=>$inLots[$i]['lot']['lotType'],
				                  'lotId'=>$inLots[$i]['lot']['lotId'],
				                  'quantity'=>$inDetails[$i]['quantity'],
				                  'unitPrice'=>$inDetails[$i]['unitPrice'],
				                  'observation'=>($inDetails[$i]['incompleteData'] == 1?'incompleteData':'')));
			}

			//Control: no tiene que quedar disponible en el deposito original
			$sql = "SELECT COUNT(*) AS total FROM (".$this->_sqlAvailableStock().") AS s
			        WHERE s.warehouseId = ".(int)$warehouseId." AND s.available > 0";
			$query = $this->company_db->query($sql);
			if ((int)$query->row()->total > 0) {
				throw new Exception("Después del traslado quedó stock disponible en el depósito ".$warehouseName.".");
			}
		}
	}

	//Cubre los faltantes del principal con su stock disponible (pedidos movidos o creados que no se
	//cubrieron con los traslados, p. ej. articulos que ya tenian stock libre en el principal)
	function _stepCoverPendingStock() {
		$P = $this->principalWarehouseId;
		$sql = "SELECT articleId FROM (".$this->_sqlAvailableStock().") AS s
		        WHERE s.warehouseId = ".$P." AND s.available > 0 AND s.outOfStock > 0
		        ORDER BY articleId";
		$query = $this->company_db->query($sql);
		foreach ($query->result_array() as $row) {
			$this->articles->updatePendingStock($row['articleId'],$P);
		}
	}

	//Registra cada reserva creada durante el proceso, con el deposito y la empresa de origen del stock
	function _logReservations($maxStocksByOrderIdBefore=0) {
		$sql = "SELECT stocksByOrder.id, stocksByOrder.orderId, stocksByOrder.detailOrderId, stocksByOrder.quantity,
		               stocksByOrder.unitPrice, stocksByOrder.stockMovementId, stocksByOrder.detailBillId,
		               detailsByOrder.articleId, orders.warehouseId, branchOffices.companyId AS orderCompanyId,
		               transfer.fromWarehouseId AS transferFromWarehouseId, transfer.originCompanyId AS transferOriginCompanyId
		        FROM stocksByOrder
		        INNER JOIN detailsByOrder ON detailsByOrder.id = stocksByOrder.detailOrderId AND detailsByOrder.deleted = 0
		        INNER JOIN orders ON orders.id = stocksByOrder.orderId AND orders.deleted = 0
		        LEFT JOIN branchOffices ON branchOffices.id = orders.branchOfficeId AND branchOffices.deleted = 0
		        LEFT JOIN stockUnificationLog AS transfer ON transfer.runId = ".$this->runId." AND transfer.action = 'TRANSFER_LOT'
		                                              AND stocksByOrder.stockMovementId > 0 AND transfer.stockMovementInId = stocksByOrder.stockMovementId
		        WHERE stocksByOrder.deleted = 0 AND stocksByOrder.id > ".(int)$maxStocksByOrderIdBefore."
		        ORDER BY stocksByOrder.id";
		$query = $this->company_db->query($sql);
		foreach ($query->result_array() as $row) {
			$fromWarehouseId = ($row['transferFromWarehouseId'] !== NULL?$row['transferFromWarehouseId']:$row['warehouseId']);
			$originCompanyId = ($row['transferOriginCompanyId'] !== NULL?$row['transferOriginCompanyId']:$this->principalCompanyId);

			$this->_log(array('action'=>'RESERVATION',
			                  'orderId'=>$row['orderId'],
			                  'detailOrderId'=>$row['detailOrderId'],
			                  'articleId'=>$row['articleId'],
			                  'fromWarehouseId'=>$fromWarehouseId,
			                  'toWarehouseId'=>$row['warehouseId'],
			                  'companyId'=>$row['orderCompanyId'],
			                  'originCompanyId'=>$originCompanyId,
			                  'stockMovementInId'=>($row['stockMovementId'] > 0?$row['stockMovementId']:NULL),
			                  'lotType'=>($row['stockMovementId'] > 0?'sm':'bill'),
			                  'lotId'=>($row['stockMovementId'] > 0?$row['stockMovementId']:$row['detailBillId']),
			                  'stocksByOrderId'=>$row['id'],
			                  'quantity'=>$row['quantity'],
			                  'unitPrice'=>$row['unitPrice']));
		}
	}

	/* ---------------------------------------------------------------------------------- */
	/* Informe                                                                            */
	/* ---------------------------------------------------------------------------------- */

	function getReport($runId=-1) {
		$runId = (int)$runId;
		$report = array();

		$query = $this->company_db->query("SELECT * FROM stockUnificationRuns WHERE id = ".$runId);
		if ($query->num_rows() <= 0) return NULL;
		$report['run'] = $query->row_array();
		$P = (int)$report['run']['principalWarehouseId'];
		$report['principalNames'] = $this->getPrincipalNames($P, $report['run']['principalCompanyId']);
		if (count($this->warehouseNames) == 0) $this->_loadWarehouseNames();
		$report['warehouseNames'] = $this->warehouseNames;

		//Totales por momento y deposito
		$sql = "SELECT moment, warehouseId, SUM(physical) AS physical, SUM(reserved) AS reserved,
		               SUM(available) AS available, SUM(outOfStock) AS outOfStock
		        FROM stockUnificationSnapshots WHERE runId = ".$runId."
		        GROUP BY moment, warehouseId ORDER BY warehouseId";
		$query = $this->company_db->query($sql);
		$report['totalsByWarehouse'] = array();
		$report['totals'] = array('BEFORE'=>array('physical'=>0,'reserved'=>0,'available'=>0,'outOfStock'=>0),
		                          'AFTER'=>array('physical'=>0,'reserved'=>0,'available'=>0,'outOfStock'=>0));
		foreach ($query->result_array() as $row) {
			$report['totalsByWarehouse'][$row['warehouseId']][$row['moment']] = $row;
			foreach (array('physical','reserved','available','outOfStock') as $field) {
				$report['totals'][$row['moment']][$field] += (float)$row[$field];
			}
		}

		//Acciones
		$query = $this->company_db->query("SELECT action, COUNT(*) AS records, SUM(IFNULL(quantity,0)) AS quantity, SUM(IFNULL(quantity,0) * IFNULL(unitPrice,0)) AS amount
		                                   FROM stockUnificationLog WHERE runId = ".$runId." GROUP BY action");
		$report['summary'] = array();
		foreach ($query->result_array() as $row) $report['summary'][$row['action']] = $row;

		$query = $this->company_db->query("SELECT stockUnificationLog.*, companies.description AS companyDescription
		                                   FROM stockUnificationLog LEFT JOIN companies ON companies.id = stockUnificationLog.companyId
		                                   WHERE runId = ".$runId." AND action = 'COMPANY_WAREHOUSE' ORDER BY stockUnificationLog.id");
		$report['companies'] = $query->result_array();

		$query = $this->company_db->query("SELECT stockUnificationLog.*, IFNULL(ordersStates.description, stockUnificationLog.observation) AS stateDescription
		                                   FROM stockUnificationLog LEFT JOIN ordersStates ON ordersStates.id = stockUnificationLog.observation AND ordersStates.deleted = 0
		                                   WHERE runId = ".$runId." AND action = 'ORDER_MOVED' ORDER BY orderId");
		$report['movedOrders'] = $query->result_array();

		$query = $this->company_db->query("SELECT stockUnificationLog.*, IFNULL(ordersStates.description, stockUnificationLog.observation) AS stateDescription
		                                   FROM stockUnificationLog LEFT JOIN ordersStates ON ordersStates.id = stockUnificationLog.observation AND ordersStates.deleted = 0
		                                   WHERE runId = ".$runId." AND action = 'ORDER_CREATED' ORDER BY orderId");
		$report['splitOrders'] = $query->result_array();

		$query = $this->company_db->query("SELECT stockUnificationLog.*, articles.code, articles.description
		                                   FROM stockUnificationLog INNER JOIN articles ON articles.id = stockUnificationLog.articleId
		                                   WHERE runId = ".$runId." AND action = 'ITEM_CANCELED' ORDER BY orderId, detailOrderId");
		$report['canceledItems'] = $query->result_array();

		//Traslados por deposito de origen
		$query = $this->company_db->query("SELECT fromWarehouseId, COUNT(DISTINCT articleId) AS articles, SUM(quantity) AS quantity, SUM(quantity * unitPrice) AS amount,
		                                          SUM(observation = 'incompleteData') AS incompleteLots, SUM(unitPrice <= 0) AS withoutPriceLots
		                                   FROM stockUnificationLog WHERE runId = ".$runId." AND action = 'TRANSFER_LOT'
		                                   GROUP BY fromWarehouseId ORDER BY fromWarehouseId");
		$report['transfers'] = $query->result_array();

		//Detalle de lotes trasladados (para exportar)
		$query = $this->company_db->query("SELECT stockUnificationLog.*, articles.code, articles.description,
		                                          originCompany.description AS originCompanyDescription
		                                   FROM stockUnificationLog
		                                   INNER JOIN articles ON articles.id = stockUnificationLog.articleId
		                                   LEFT JOIN companies AS originCompany ON originCompany.id = stockUnificationLog.originCompanyId
		                                   WHERE runId = ".$runId." AND action = 'TRANSFER_LOT'
		                                   ORDER BY stockUnificationLog.fromWarehouseId, articles.description, stockUnificationLog.id");
		$report['transferLots'] = $query->result_array();

		//Reservas creadas
		$sql = "SELECT stockUnificationLog.*, articles.code, articles.description,
		               orderCompany.description AS orderCompanyDescription, originCompany.description AS originCompanyDescription
		        FROM stockUnificationLog
		        INNER JOIN articles ON articles.id = stockUnificationLog.articleId
		        LEFT JOIN companies AS orderCompany ON orderCompany.id = stockUnificationLog.companyId
		        LEFT JOIN companies AS originCompany ON originCompany.id = stockUnificationLog.originCompanyId
		        WHERE runId = ".$runId." AND action = 'RESERVATION'
		        ORDER BY articles.description, stockUnificationLog.orderId";
		$query = $this->company_db->query($sql);
		$report['reservations'] = $query->result_array();

		//Stock de una empresa que cubrio pedidos de otra
		$sql = "SELECT originCompany.description AS originCompanyDescription, orderCompany.description AS orderCompanyDescription,
		               SUM(stockUnificationLog.quantity) AS quantity, SUM(stockUnificationLog.quantity * stockUnificationLog.unitPrice) AS amount
		        FROM stockUnificationLog
		        LEFT JOIN companies AS orderCompany ON orderCompany.id = stockUnificationLog.companyId
		        LEFT JOIN companies AS originCompany ON originCompany.id = stockUnificationLog.originCompanyId
		        WHERE runId = ".$runId." AND action = 'RESERVATION'
		        GROUP BY originCompany.description, orderCompany.description
		        ORDER BY originCompany.description, orderCompany.description";
		$query = $this->company_db->query($sql);
		$report['companyCoverage'] = $query->result_array();

		//Articulos cuyo disponible cambio (por unificar, sumando todos los depositos)
		$sql = "SELECT articles.code, articles.description,
		               SUM(IF(s.moment = 'BEFORE', s.available, 0)) AS availableBefore,
		               SUM(IF(s.moment = 'AFTER', s.available, 0)) AS availableAfter,
		               SUM(IF(s.moment = 'BEFORE', s.outOfStock, 0)) AS outOfStockBefore,
		               SUM(IF(s.moment = 'AFTER', s.outOfStock, 0)) AS outOfStockAfter
		        FROM stockUnificationSnapshots AS s INNER JOIN articles ON articles.id = s.articleId
		        WHERE s.runId = ".$runId."
		        GROUP BY s.articleId, articles.code, articles.description
		        HAVING SUM(IF(s.moment = 'BEFORE', s.available, 0)) <> SUM(IF(s.moment = 'AFTER', s.available, 0))
		        ORDER BY articles.description";
		$query = $this->company_db->query($sql);
		$report['changedArticles'] = $query->result_array();

		//Articulos con stock en el principal sin ubicacion cargada
		$sql = "SELECT articles.code, articles.description, s.physical
		        FROM stockUnificationSnapshots AS s INNER JOIN articles ON articles.id = s.articleId
		        WHERE s.runId = ".$runId." AND s.moment = 'AFTER' AND s.warehouseId = ".$P." AND s.physical > 0
		              AND NOT EXISTS (SELECT articlesLocation.id FROM articlesLocation
		                              WHERE articlesLocation.deleted = 0 AND articlesLocation.articleId = s.articleId
		                                    AND articlesLocation.warehouseId = ".$P."
		                                    AND (articlesLocation.corridor <> '' OR articlesLocation.shelf <> ''))
		        ORDER BY articles.description";
		$query = $this->company_db->query($sql);
		$report['withoutLocation'] = $query->result_array();

		$query = $this->company_db->query("SELECT observation FROM stockUnificationLog WHERE runId = ".$runId." AND action = 'WARNING' ORDER BY id");
		$report['warnings'] = array();
		foreach ($query->result_array() as $row) $report['warnings'][] = $row['observation'];

		$reserved = (isset($report['summary']['RESERVATION'])?(float)$report['summary']['RESERVATION']['quantity']:0);
		$report['check'] = array('availableBefore'=>$report['totals']['BEFORE']['available'],
		                         'availableAfter'=>$report['totals']['AFTER']['available'],
		                         'reservedDuringRun'=>$reserved,
		                         'ok'=>(abs($report['totals']['BEFORE']['available'] - $reserved - $report['totals']['AFTER']['available']) < 0.01));

		return $report;
	}

	//Id y descripcion del deposito y la empresa principales, para los titulos
	function getPrincipalNames($warehouseId=-1, $companyId=-1) {
		$names = array('warehouse'=>'', 'company'=>'');

		$query = $this->company_db->query("SELECT description FROM warehouses WHERE deleted = 0 AND id = ".(int)$warehouseId);
		if ($query->num_rows() > 0) $names['warehouse'] = $query->row()->description;

		$query = $this->company_db->query("SELECT description FROM companies WHERE deleted = 0 AND id = ".(int)$companyId);
		if ($query->num_rows() > 0) $names['company'] = $query->row()->description;

		return $names;
	}

	function getRuns() {
		$query = $this->company_db->query("SELECT stockUnificationRuns.*, users.username
		                                   FROM stockUnificationRuns LEFT JOIN users ON users.id = stockUnificationRuns.userId
		                                   ORDER BY stockUnificationRuns.id DESC");
		return $query->result_array();
	}

	/* ---------------------------------------------------------------------------------- */
	/* Auxiliares                                                                         */
	/* ---------------------------------------------------------------------------------- */

	//Stock fisico por articulo y deposito (mismo calculo que getStockArticle), con filtro sobre families.
	//Solo registros no borrados: movimientos, facturas y sus items, remitos y sus items, articulos, familias y depositos.
	function _sqlPhysicalStock($familyFilter="families.affectsStock = 1", $articleFilter="articles.deleted = 0") {
		return "SELECT stock.articleId, stock.warehouseId, SUM(stock.quantity) AS physical
		        FROM (
		            SELECT articleId, warehouseId, quantity * IF(input = 1, 1, -1) AS quantity
		            FROM stockMovements WHERE deleted = 0
		            UNION ALL
		            SELECT detailsByBill.articleId, bills.warehouseId, detailsByBill.quantity
		            FROM detailsByBill INNER JOIN bills ON detailsByBill.billId = bills.id
		            WHERE detailsByBill.deleted = 0 AND bills.deleted = 0
		            UNION ALL
		            SELECT detailsByDeliveryNotes.articleId, detailsByDeliveryNotes.warehouseId, detailsByDeliveryNotes.quantity * -1
		            FROM detailsByDeliveryNotes INNER JOIN deliveryNotes ON detailsByDeliveryNotes.deliveryNoteId = deliveryNotes.id
		            WHERE detailsByDeliveryNotes.deleted = 0 AND deliveryNotes.deleted = 0
		        ) AS stock
		        INNER JOIN articles ON articles.id = stock.articleId
		        INNER JOIN families ON families.id = articles.familyId
		        INNER JOIN warehouses ON warehouses.id = stock.warehouseId
		        WHERE ".$articleFilter." AND families.deleted = 0 AND warehouses.deleted = 0 AND ".$familyFilter."
		        GROUP BY stock.articleId, stock.warehouseId";
	}

	//Fisico, reservado, disponible y faltante por articulo y deposito (articulos que manejan stock).
	//Mismo calculo que getStockArticle: disponible = fisico - reservado (minimo 0).
	function _sqlAvailableStock() {
		return "SELECT s.articleId, s.warehouseId, SUM(s.physical) AS physical, SUM(s.reserved) AS reserved,
		               GREATEST(SUM(s.physical) - SUM(s.reserved), 0) AS available, GREATEST(SUM(s.outOfStock), 0) AS outOfStock
		        FROM (
		            SELECT articleId, warehouseId, physical, 0 AS reserved, 0 AS outOfStock
		            FROM (".$this->_sqlPhysicalStock("families.affectsStock = 1").") AS p
		            UNION ALL
		            SELECT detailsByOrder.articleId, orders.warehouseId, 0,
		                   detailsByOrder.readyQuantity - detailsByOrder.deliveredQuantity,
		                   detailsByOrder.quantity - detailsByOrder.readyQuantity
		            FROM detailsByOrder
		            INNER JOIN orders ON orders.id = detailsByOrder.orderId
		            INNER JOIN articles ON articles.id = detailsByOrder.articleId
		            INNER JOIN families ON families.id = articles.familyId
		            INNER JOIN warehouses ON warehouses.id = orders.warehouseId
		            WHERE orders.deleted = 0 AND detailsByOrder.deleted = 0 AND articles.deleted = 0 AND families.deleted = 0
		                  AND warehouses.deleted = 0 AND families.affectsStock = 1
		                  AND NOT orders.stateId IN (".self::INACTIVE_STATES.")
		        ) AS s
		        GROUP BY s.articleId, s.warehouseId";
	}

	function _takeSnapshot($moment='BEFORE') {
		$sql = "INSERT INTO stockUnificationSnapshots (runId, moment, articleId, warehouseId, physical, reserved, available, outOfStock)
		        SELECT ".$this->runId.", ".$this->company_db->escape($moment).", articleId, warehouseId, physical, reserved, available, outOfStock
		        FROM (".$this->_sqlAvailableStock().") AS s
		        WHERE s.physical <> 0 OR s.reserved <> 0 OR s.outOfStock <> 0";
		$this->company_db->query($sql);
		$this->_checkDbError('foto del stock ('.$moment.')');
	}

	function _getAffectsStockArticleIds() {
		$ids = array();
		$query = $this->company_db->query("SELECT articles.id FROM articles INNER JOIN families ON families.id = articles.familyId WHERE articles.deleted = 0 AND families.deleted = 0 AND families.affectsStock = 1");
		foreach ($query->result_array() as $row) $ids[(int)$row['id']] = true;
		return $ids;
	}

	function _loadWarehouseNames() {
		$this->warehouseNames = array();
		$query = $this->company_db->query("SELECT id, description FROM warehouses WHERE deleted = 0 ORDER BY id");
		foreach ($query->result_array() as $row) $this->warehouseNames[(int)$row['id']] = $row['description'];
	}

	//Empresa de cada deposito original, tomada ANTES de pasar las empresas al principal
	function _loadOriginCompanies() {
		$this->originCompanies = array();
		foreach ($this->warehouseNames as $warehouseId => $name) {
			$this->originCompanies[$warehouseId] = (int)$this->warehouses->getFirstCompanyByWarehouse($warehouseId);
		}
	}

	function _warehouseName($warehouseId) {
		return (isset($this->warehouseNames[(int)$warehouseId])?$this->warehouseNames[(int)$warehouseId]:"id ".(int)$warehouseId);
	}

	function _log($data) {
		$fields = array('action','orderId','newOrderId','detailOrderId','articleId','fromWarehouseId','toWarehouseId','companyId',
		                'originCompanyId','stockMovementOutId','stockMovementInId','lotType','lotId','stocksByOrderId','quantity','unitPrice');
		$this->company_db->set('runId',$this->runId);
		$this->company_db->set('date',getCurrentDate());
		foreach ($fields as $field) {
			$this->company_db->set($field,(isset($data[$field])?$data[$field]:NULL));
		}
		$this->company_db->set('observation',(isset($data['observation'])?mb_substr($data['observation'],0,500):''));
		$this->company_db->insert('stockUnificationLog');
		$this->_checkDbError('registro del log');
	}

	function _checkDbError($context='') {
		$error = $this->company_db->error();
		if ((int)$error['code'] != 0) {
			throw new Exception("Error de base de datos en ".$context.": ".$error['message']);
		}
	}
}
