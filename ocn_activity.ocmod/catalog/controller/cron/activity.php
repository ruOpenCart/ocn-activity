<?php
namespace Opencart\Catalog\Controller\Extension\OcnActivity\Cron;

class Activity extends \Opencart\System\Engine\Controller {
	public function index(int $cron_id, string $code): void {
		if ($code !== 'ocn_activity' || $cron_id < 1) return;
		$days = (int)$this->config->get('other_activity_days');
		if ($days >= 1 && $days <= 3650) {
			$this->db->query("DELETE FROM `".DB_PREFIX."ocn_activity` WHERE created < DATE_SUB(NOW(), INTERVAL $days DAY) ORDER BY id LIMIT 500");
		}
	}
}
