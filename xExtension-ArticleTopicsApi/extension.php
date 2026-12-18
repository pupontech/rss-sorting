<?php
declare(strict_types=1);

/**
 * Tiny FreshRSS system extension that exposes ArticleTopicsApi via
 * `/api/misc.php?ext=ArticleTopicsApi` while keeping xExtension-ArticleTopics
 * as a standard per-user extension.
 */
final class ArticleTopicsApiExtension extends Minz_Extension {
	public function init(): void {
		$this->registerHook(Minz_HookType::ApiMisc, [$this, 'handleApiMisc']);
	}

	public function handleApiMisc(): void {
		$apiFile = dirname($this->getPath()) . '/xExtension-ArticleTopics/lib/ArticleTopicsApi.php';
		if (!is_file($apiFile)) {
			http_response_code(503);
			header('Content-Type: application/json; charset=utf-8');
			echo '{"ok":false,"error":"xExtension-ArticleTopics is not installed."}';
			return;
		}
		require_once $apiFile;
		ArticleTopicsApi::handleHttpRequest();
	}
}
