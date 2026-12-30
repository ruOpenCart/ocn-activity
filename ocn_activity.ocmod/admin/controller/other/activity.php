<?php
namespace Opencart\Admin\Controller\Extension\OcnActivity\Other;

class Activity extends \Opencart\System\Engine\Controller {
	private const ROUTE = 'extension/ocn_activity/other/activity';
	private const KIT = 'extension/ocn_activity/kit/';

	private function model() {
		$this->load->model(self::ROUTE);
		return $this->model_extension_ocn_activity_other_activity;
	}

	public function install(): void {
		if (!$this->user->hasPermission('modify', 'extension/other')) return;
		$this->load->model(self::KIT . 'setup');
		$this->model_extension_ocn_activity_kit_setup->install();
		$this->model()->setup();
		$this->load->model('user/user_group');
		$this->model_user_user_group->addPermission($this->user->getGroupId(),'modify',self::ROUTE.'/purge');
	}

	public function uninstall(): void {
		if (!$this->user->hasPermission('modify', 'extension/other')) return;
		$this->load->model(self::KIT . 'setup');
		$this->model_extension_ocn_activity_kit_setup->uninstall();
		$this->model()->remove();
	}

	public function release(): void {
		$this->load->model(self::KIT . 'version');
		$this->model_extension_ocn_activity_kit_version->endpoint(self::ROUTE);
	}

	public function index(): void {
		if (!$this->user->hasPermission('access', self::ROUTE)) return;
		$this->load->language(self::ROUTE);
		$this->document->setTitle($this->language->get('heading_title'));
		$token = 'user_token=' . $this->session->data['user_token'];
		$modify = $this->user->hasPermission('modify', self::ROUTE);
		$data = ['modify'=>$modify,'action'=>$this->url->link(self::ROUTE,$token),
			'back'=>$this->url->link('marketplace/extension',$token . '&type=other')];
		$post = $this->request->post;
		$get = $this->request->get;
		$model = $this->model();
		try {
			if ($post && !$modify) throw new \RuntimeException();
			$id = (int)($get['snapshot'] ?? 0);
			$op = $post['op'] ?? '';
			if ($op) {
				if (empty($post['confirm'])) throw new \RuntimeException();
				if ($op === 'retention') {
					if (!$this->user->hasPermission('modify',self::ROUTE.'/purge')) throw new \RuntimeException();
					$days = filter_var($post['days'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>0,'max_range'=>3650]]);
					if ($days===false) throw new \RuntimeException();
					$this->load->model('setting/setting');
					$this->model_setting_setting->editSetting('other_activity',['other_activity_days'=>$days]);
				} else {
					if (($this->session->data['ocn_activity_view'] ?? 0)!==(int)$post['snapshot']) throw new \RuntimeException();
					unset($this->session->data['ocn_activity_view']);
					$model->apply((int)$post['snapshot'],$op,(string)($post['field'] ?? ''));
				}
				$this->response->redirect($data['action'].'&done=1');
				return;
			}
			$data['days'] = (int)$this->config->get('other_activity_days');
			$data['purge'] = $this->user->hasPermission('modify',self::ROUTE.'/purge');
			$data['done'] = !empty($get['done']);
			$get['offset'] = min(1000000,max(0,(int)($get['offset'] ?? 0)));
			$data['filter'] = $get;
			$data['rows'] = $model->listing($get);
			$data['user_token'] = $this->session->data['user_token'];
			if ($id) {
				$data['entry'] = $model->entry($id);
				$this->session->data['ocn_activity_view'] = $id;
				$data['details'] = json_encode($data['entry']['payload'], JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT);
			}
		} catch (\Throwable $e) {
			$data['error'] = $this->language->get('error_action');
		}
		$this->load->model(self::KIT . 'version');
		$data['panel'] = $this->model_extension_ocn_activity_kit_version->panel(self::ROUTE);
		$data['notice'] = (require DIR_EXTENSION . 'ocn_activity/system/library/kit/notice.php')((string)$this->config->get('config_language_admin'));
		foreach (['header','column_left','footer'] as $part) $data[$part] = $this->load->controller('common/' . $part);
		$this->response->setOutput($this->load->view(self::ROUTE, $data));
	}
	public function before(string &$route,array &$args): void {
		$this->model()->track($route,$args,false,0);
	}

	public function after(string &$route,array &$args,&$output): void {
		$this->model()->track($route,$args,true,is_numeric($output)?(int)$output:0);
	}
}
