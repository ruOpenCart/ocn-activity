<?php
namespace Opencart\Admin\Model\Extension\OcnActivity\Other;

class Activity extends \Opencart\System\Engine\Model {
	private const ROUTE = 'extension/ocn_activity/other/activity';
	private const TYPES = ['product'=>'catalog/product','order'=>'sale/order','setting'=>'setting/setting'];
	private const HOOKS = [
		'extension/ocn_admin/catalog_work.inline/before'=>'before',
		'extension/ocn_admin/catalog_work.inline/after'=>'after',
		'extension/ocn_admin/catalog_work.bulkApply/before'=>'before',
		'extension/ocn_admin/catalog_work.bulkApply/after'=>'after',
		'catalog/product.editProduct/before'=>'before','catalog/product.editProduct/after'=>'after',
		'catalog/product.deleteProduct/before'=>'before','catalog/product.deleteProduct/after'=>'after',
		'catalog/product.addProduct/after'=>'after',
		'setting/setting.editSetting/before'=>'before','setting/setting.editSetting/after'=>'after',
		'sale/order.deleteOrder/before'=>'before','sale/order.deleteOrder/after'=>'after',
		'sale/order.call/before'=>'before','sale/order.call/after'=>'after'
	];
	private const SAFE = ['price','quantity','status','sort_order','model','minimum','subtract','shipping'];
	private const OPTIONS = ['config_currency','config_language_catalog','config_language_admin','config_country_id','config_seo_url','config_maintenance','config_stock_checkout','config_checkout_id','config_account_id','config_theme','config_timezone'];
	private static array $pending = [];

	private function read(string $kind,int $id): array {
		$p=DB_PREFIX;
		if ($kind==='setting') {
			$keys=implode("','",self::OPTIONS);
			return array_column($this->db->query("SELECT `key`,value FROM `{$p}setting` WHERE store_id=$id AND code='config' AND `key` IN ('$keys')")->rows,'value','key');
		}
		if ($kind==='order') {
			$row=$this->db->query("SELECT total,currency_code,order_status_id FROM `{$p}order` WHERE order_id=$id")->row;
			if ($row) $row['products']=$this->db->query("SELECT product_id,quantity,price FROM `{$p}order_product` WHERE order_id=$id ORDER BY product_id,order_product_id")->rows;
			return $row;
		}
		$row=$this->db->query("SELECT ".implode(',',self::SAFE).',manufacturer_id'." FROM `{$p}product` WHERE product_id=$id")->row;
		if ($row) {
			$row['sku'] = array_column($this->db->query("SELECT value FROM `{$p}product_code` WHERE product_id=$id AND code='SKU' ORDER BY value")->rows,'value');
			$row['categories'] = array_column($this->db->query("SELECT category_id FROM `{$p}product_to_category` WHERE product_id=$id ORDER BY category_id")->rows,'category_id');
			$row['attributes'] = $this->db->query("SELECT attribute_id,language_id,text FROM `{$p}product_attribute` WHERE product_id=$id ORDER BY attribute_id,language_id")->rows;
		}
		if ($row) $row['names']=array_column($this->db->query("SELECT language_id,name FROM `{$p}product_description` WHERE product_id=$id")->rows,'name','language_id');
		return $row;
	}

	public function track(string $route,array $args,bool $after,int $result): void {
		if (!isset(self::HOOKS[$route.($after?'/after':'/before')])) return;
		if ($route==='extension/ocn_admin/catalog_work.inline') $route='catalog/product.editProduct';
		if ($route==='extension/ocn_admin/catalog_work.bulkApply') {
			if (!$this->allowed('product','modify')) return;
			foreach (array_keys($args[0] ?? []) as $id) {
				$this->track('catalog/product.editProduct',[(int)$id],$after,0);
			}
			return;
		}
		$kind=array_search(explode('.',$route)[0],self::TYPES,true);
		if (!$kind || !$this->allowed($kind,'modify')) return;
		if ($kind==='setting') {
			if (($args[0] ?? '')!=='config') return;
			$id=(int)($args[2] ?? 0);
		} elseif ($route==='sale/order.call') {
			$id=(int)($this->request->get['order_id'] ?? $this->request->post['order_id'] ?? 0);
			if (!$id) return;
		} else {
			$id=$route==='catalog/product.addProduct'?$result:(int)$args[0];
		}

		$key=$route.'/'.$id;
		if (!$after) {
			self::$pending[$key]=$this->read($kind,$id);
			return;
		}
		if (!isset(self::$pending[$key]) && $route!=='catalog/product.addProduct') return;
		$before=self::$pending[$key] ?? [];
		unset(self::$pending[$key]);
		$this->diff($kind,$id,$before,$this->read($kind,$id));
	}

	private function diff(string $kind,int $id,array $before,array $after): void {
		$changes=[];
		foreach (array_keys($before+$after) as $key) {
			if (($before[$key] ?? null)!==($after[$key] ?? null)) {
				$changes[$key]=['before'=>$before[$key] ?? null,'after'=>$after[$key] ?? null];
			}
		}
		if ($changes) $this->record($kind,$id,$changes);
	}

	private function change(array $r,string $op,string $field): void {
		if ($r['kind']!=='product' || $op!=='undo' || !in_array($field,self::SAFE,true)) throw new \RuntimeException();
		$id=(int)$r['entity_id'];
		$diff=$r['payload'][$field] ?? [];
		if (!isset($diff['before'],$diff['after'])) throw new \RuntimeException();
		$table=DB_PREFIX.'product';
		$row=$this->db->query("SELECT `$field` FROM `$table` WHERE product_id=$id FOR UPDATE")->row;
		if (!$row || $row[$field]!==$diff['after']) throw new \RuntimeException();
		$this->db->query("UPDATE `$table` SET `$field`='".$this->db->escape((string)$diff['before'])."',date_modified=NOW() WHERE product_id=$id");
		$this->diff('product',$id,$row,[$field=>$diff['before']]);
	}

	public function setup(): void {
		$this->db->query("CREATE TABLE IF NOT EXISTS `" . DB_PREFIX . "ocn_activity` (
			id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, kind VARCHAR(32) NOT NULL,
			entity_id INT UNSIGNED NOT NULL, user_id INT UNSIGNED NOT NULL, created DATETIME NOT NULL,
			payload MEDIUMTEXT NOT NULL, KEY age (created), KEY entity(kind,entity_id)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
		$this->load->model('setting/event');
		$this->load->model('setting/cron');
		$this->remove();
		foreach (self::HOOKS as $trigger=>$method) {
			$this->model_setting_event->addEvent([
				'code'=>'ocn_activity','description'=>'OCN Activity','trigger'=>(str_starts_with($trigger,'sale/order.call/')?'admin/controller/':'admin/model/').$trigger,
				'action'=>self::ROUTE.'.'.$method,'status'=>1,'sort_order'=>1
			]);
		}
		$this->model_setting_cron->addCron('ocn_activity','OCN Activity','day','extension/ocn_activity/cron/activity',true);
	}

	public function remove(): void {
		$this->load->model('setting/event');
		$this->load->model('setting/cron');
		$this->model_setting_event->deleteEventByCode('ocn_activity');
		$this->model_setting_cron->deleteCronByCode('ocn_activity');
	}

	private function record(string $kind,int $id,array $payload): void {
		$json = json_encode($payload, JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
		if (strlen($json)>12000000) throw new \RuntimeException('Snapshot too large');
		$this->db->query("INSERT INTO `".DB_PREFIX."ocn_activity` SET kind='".$this->db->escape($kind)."',entity_id=".$id.",user_id=".(int)$this->user->getId().",created=NOW(),payload='".$this->db->escape($json)."'");
	}

	private function allowed(string $kind,string $right): bool {
		return isset(self::TYPES[$kind]) && $this->user->hasPermission($right,self::TYPES[$kind]);
	}

	public function listing(array $filter): array {
		$where = [];
		foreach (self::TYPES as $kind=>$route) {
			if ($this->allowed($kind,'access') && (empty($filter['kind']) || $filter['kind']===$kind)) $where[]="'$kind'";
		}
		if (!$where) return [];
		$cond = "kind IN (".implode(',',$where).")";
		foreach (['user_id','entity_id'] as $key) if (!empty($filter[$key])) $cond.=" AND $key=".(int)$filter[$key];
		if (!empty($filter['date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/D',$filter['date'])) $cond.=" AND DATE(created)='".$filter['date']."'";
		$offset = min(1000000,max(0,(int)($filter['offset'] ?? 0)));
		return $this->db->query("SELECT id,kind,user_id,entity_id,created FROM `".DB_PREFIX."ocn_activity` WHERE $cond ORDER BY id DESC LIMIT $offset,50")->rows;
	}

	public function entry(int $id,bool $lock=false): array {
		$r = $this->db->query("SELECT * FROM `".DB_PREFIX."ocn_activity` WHERE id=$id".($lock?' FOR UPDATE':''))->row;
		if (!$r || !$this->allowed($r['kind'],$lock?'modify':'access')) throw new \RuntimeException();
		$r['payload'] = json_decode($r['payload'],true,512,JSON_THROW_ON_ERROR);
		return $r;
	}

	public function apply(int $id,string $op,string $field): void {
		$this->db->query('START TRANSACTION');
		try {
			$r = $this->entry($id,true);
			$this->change($r,$op,$field);
			$this->db->query('COMMIT');
		} catch (\Throwable $e) {
			$this->db->query('ROLLBACK');
			throw $e;
		}
		foreach (['product','category','manufacturer','information','article','seo_url','setting'] as $key) $this->cache->delete($key);
	}
}
