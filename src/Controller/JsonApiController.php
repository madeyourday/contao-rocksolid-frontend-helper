<?php
/*
 * Copyright MADE/YOUR/DAY OG <mail@madeyourday.net>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace MadeYourDay\RockSolidFrontendHelper\Controller;

use Contao\ContentModel;
use Contao\Controller;
use Contao\CoreBundle\Exception\RedirectResponseException;
use Contao\CoreBundle\Framework\FrameworkAwareInterface;
use Contao\CoreBundle\Framework\FrameworkAwareTrait;
use Contao\CoreBundle\Security\ContaoCorePermissions;
use Contao\DataContainer;
use Contao\Input;
use Contao\System;
use Doctrine\DBAL\Connection;
use MadeYourDay\RockSolidFrontendHelper\ElementBuilder;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * RockSolid Frontend Helper JSON API
 *
 * @author Martin Auswöger <martin@madeyourday.net>
 */
class JsonApiController extends AbstractController implements FrameworkAwareInterface
{
	use FrameworkAwareTrait;

	public function elementsAction(
		Request $request,
		ElementBuilder $elementBuilder,
		AuthorizationCheckerInterface $authorizationChecker
	): Response {
		if (!is_string($request->query->get('table'))) {
			throw new NotFoundHttpException();
		}

		// Only tl_content is supported so far
		if ($request->query->get('table') !== 'tl_content') {
			throw new NotFoundHttpException();
		}

		$this->framework->initialize();

		return $this->json(
			array_filter(
				$elementBuilder->getElements($request->query->get('table')),
				fn ($element, $type) => $this->canInsertElement($authorizationChecker, $type, $element),
				ARRAY_FILTER_USE_BOTH
			)
		);
	}

	public function insertAction(
		Request $request,
		ElementBuilder $elementBuilder,
		Connection $connection,
		AuthorizationCheckerInterface $authorizationChecker
	): Response {
		$this->framework->initialize();

		$table = $request->request->get('table');
		$act = $request->request->get('act');

		if (!is_string($table) || !is_string($act)) {
			throw new \InvalidArgumentException();
		}

		// Only tl_content is supported so far
		if ($table !== 'tl_content') {
			throw new NotFoundHttpException();
		}

		if ($act !== 'create' && $act !== 'cut') {
			throw new \InvalidArgumentException('Unknown act "'.$act.'"');
		}

		[$ptable, $parentId] = $this->parseParent($request);

		if ($act === 'create') {
			$type = $request->request->get('type');
			$elements = $elementBuilder->getElements($table);

			if (!is_string($type) || !$this->canInsertElement($authorizationChecker, $type, $elements[$type] ?? [])) {
				throw new AccessDeniedHttpException();
			}
		}

		$previousId = null;

		if ($request->request->get('position') === 'before') {
			$content = $this->framework
				->getAdapter(ContentModel::class)
				->findByPk($request->request->get('pid'))
			;
			$previousId = $connection
				->fetchOne('
					SELECT id
					FROM tl_content
					WHERE pid = :pid
						AND ptable = :ptable
						AND sorting < :sorting
					ORDER BY sorting DESC
					LIMIT 1
				', [
					'pid' => $content->pid,
					'ptable' => $content->ptable,
					'sorting' => $content->sorting,
				])
			;
		}

		$this->mockInsertGetParameters($request, $ptable, $parentId, $previousId);
		$result = ['success' => true];

		// Create a new element at the specified position
		if ($act === 'create') {
			$id = $this->callDcaMethod($act, $table, $ptable);
			if (!$id) {
				throw new \RuntimeException('Unable to create element.');
			}
			$this->updateDefaultValues($elementBuilder, $connection, $id, $table, $type);
			$result['table'] = $table;
			$result['id'] = $id;
		}
		// Move all passed elements to the new position
		else {
			foreach (array_reverse(explode(',', $request->request->get('ids'))) as $id) {
				$this->callDcaMethod($act, $table, $ptable, $id);
			}
		}

		return $this->json($result);
	}

	/**
	 * @param Request $request
	 *
	 * @return Response
	 */
	public function deleteAction(Request $request)
	{
		$this->framework->initialize();

		$table = $request->request->get('table');
		$ids = array_values(array_map('intval', $request->request->all('ids')));

		if (!is_string($table) || !$ids) {
			throw new \InvalidArgumentException();
		}

		// Only tl_content is supported so far
		if ($table !== 'tl_content') {
			throw new NotFoundHttpException();
		}

		[$ptable] = $this->parseParent($request);
		$input = $this->framework->getAdapter(Input::class);
		$params = [
			'act' => 'delete',
			'rt' => $request->request->get('REQUEST_TOKEN'),
		];

		if ($ptable === 'tl_article') {
			$params['do'] = 'article';
		}

		foreach ($params as $key => $value) {
			$input->setGet($key, $value);
		}

		foreach ($ids as $id) {
			$this->callDcaMethod('delete', $table, $ptable, $id);
		}

		return $this->json(['success' => true]);
	}

	private function canInsertElement(AuthorizationCheckerInterface $authorizationChecker, string $type, array $element): bool
	{
		return !empty($element['insert']) && $authorizationChecker->isGranted(ContaoCorePermissions::USER_CAN_ACCESS_ELEMENT_TYPE, $type);
	}

	/**
	 * @return array{string, int}
	 */
	private function parseParent(Request $request): array
	{
		$parent = explode(':', (string) $request->request->get('parent'), 2);

		if (!isset($parent[1]) || !ctype_digit($parent[1])) {
			throw new BadRequestHttpException();
		}

		[$ptable, $parentId] = $parent;

		// Follow Contao's DynamicPtableListener, but the helper has no current backend module.
		foreach (array_merge(...array_values($GLOBALS['BE_MOD'] ?? [])) as $module) {
			if (!is_array($module['tables'] ?? null) || !in_array($ptable, $module['tables'], true)) {
				continue;
			}

			$this->framework->getAdapter(Controller::class)->loadDataContainer($ptable);

			if (in_array('tl_content', $GLOBALS['TL_DCA'][$ptable]['config']['ctable'] ?? [], true)) {
				return [$ptable, (int) $parentId];
			}

			break;
		}

		throw new BadRequestHttpException();
	}

	/**
	 * Mock get parameters for the data container
	 *
	 * @param Request  $request
	 * @param string   $ptable
	 * @param int      $parentId
	 * @param int|null $previousId
	 */
	private function mockInsertGetParameters(Request $request, $ptable, $parentId, $previousId)
	{
		$params = [
			'act' => $request->request->get('act'),
			'rt' => $request->request->get('REQUEST_TOKEN'),
			'pid' => $request->request->get('pid'),
			'mode' => '1',
		];

		if ($ptable === 'tl_article') {
			$params['do'] = 'article';
		}

		if ($request->request->get('position') === 'before') {
			if ($previousId) {
				$params['pid'] = (string) $previousId;
			}
			else {
				$params['pid'] = (string) $parentId;
				$params['mode'] = '2';
			}
		}

		$input = $this->framework->getAdapter(Input::class);

		foreach ($params as $key => $value) {
			$input->setGet($key, $value);
		}

		if (!defined('CURRENT_ID')) {
			define('CURRENT_ID', (string) $parentId);
		}
	}

	/**
	 * Call a DCA method
	 *
	 * @param string $act
	 * @param string $table
	 * @param string $ptable
	 * @param int    $id
	 *
	 * @return int|null ID of the created element
	 */
	private function callDcaMethod($act, $table, $ptable = null, $id = null)
	{
		$input = $this->framework->getAdapter(Input::class);
		$controller = $this->framework->getAdapter(Controller::class);
		$system = $this->framework->getAdapter(System::class);

		if ($id) {
			$input->setGet('id', (string) $id);
		}

		$input->setGet('table', $table);
		$system->loadLanguageFile('default');
		$system->loadLanguageFile($table);
		$controller->loadDataContainer($table);
		$GLOBALS['TL_DCA']['tl_content']['config']['ptable'] = $ptable;

		$driver = DataContainer::getDriverForTable($table);
		$dca = new $driver($table);
		$newElementId = null;

		try {
			$dca->$act();
		}
		catch (RedirectResponseException $exception) {
			parse_str(parse_url($exception->getResponse()->headers->get('Location'), PHP_URL_QUERY), $params);
			if (isset($params['id'])) {
				$newElementId = (int) $params['id'];
			}
		}

		return $newElementId;
	}

	/**
	 * Update the database record with the default values from the element providers
	 *
	 * @param ElementBuilder $elementBuilder
	 * @param Connection     $connection
	 * @param int            $id
	 * @param string         $table
	 * @param string         $type
	 */
	private function updateDefaultValues(ElementBuilder $elementBuilder, Connection $connection, $id, $table, $type)
	{
		$values = $elementBuilder->getDefaultValues($table, $type);

		$values['type'] = $type;
		$values['tstamp'] ??= time();

		$connection->update($table, $values, ['id' => $id]);
	}
}
