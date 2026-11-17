<?php

namespace SimpleTasks;

use AtMentions\MentionParser;
use DateTime;
use Exception;
use MediaWiki\Extension\Checklists\ChecklistItem;
use MediaWiki\Extension\Checklists\ChecklistManager;
use MediaWiki\Extension\DateTimeTools\DateTimeParser;
use MediaWiki\HookContainer\HookContainer;
use MediaWiki\Language\Language;
use MediaWiki\Title\Title;
use MediaWiki\User\ActorNormalization;
use MediaWiki\User\UserFactory;
use MediaWiki\User\UserIdentity;
use MWStake\MediaWiki\Component\Events\Notifier;
use RefreshTasks;
use SimpleTasks\Event\TaskEvent;
use Wikimedia\Rdbms\IDatabase;
use Wikimedia\Rdbms\ILoadBalancer;

class SimpleTaskManager {

	/** @var ChecklistManager */
	private $checklistManager;

	/** @var ILoadBalancer */
	private $loadBalancer;

	/** @var UserFactory */
	private $userFactory;

	/** @var MentionParser */
	private $mentionParser;

	/** @var DateTimeParser */
	private $dateTimeParser;

	/** @var Notifier */
	private $notifier;

	/** @var array */
	private $userCondition = [];

	/** @var array */
	private $namespaceCondition = [];

	/** @var array */
	private $completedCondition = [];

	/** @var array */
	private $conds = [];

	/** @var Language */
	private $contentLanguage;

	/** @var HookContainer */
	private $hookContainer;

	/** @var ActorNormalization */
	private $actorNormalization;

	/**
	 * @param ILoadBalancer $loadBalancer
	 * @param ChecklistManager $checklistManager
	 * @param UserFactory $userFactory
	 * @param MentionParser $mentionParser
	 * @param DateTimeParser $dateTimeParser
	 * @param Notifier $notifier
	 * @param Language $contentLanguage
	 * @param HookContainer $hookContainer
	 * @param ActorNormalization $actorNormalization
	 */
	public function __construct(
		ILoadBalancer $loadBalancer, ChecklistManager $checklistManager, UserFactory $userFactory,
		MentionParser $mentionParser, DateTimeParser $dateTimeParser, Notifier $notifier,
		Language $contentLanguage, HookContainer $hookContainer, ActorNormalization $actorNormalization
	) {
		$this->loadBalancer = $loadBalancer;
		$this->checklistManager = $checklistManager;
		$this->userFactory = $userFactory;
		$this->mentionParser = $mentionParser;
		$this->dateTimeParser = $dateTimeParser;
		$this->notifier = $notifier;
		$this->contentLanguage = $contentLanguage;
		$this->hookContainer = $hookContainer;
		$this->actorNormalization = $actorNormalization;
	}

	/**
	 * Create task from the checklist item, if applicable
	 * @param ChecklistItem $check
	 *
	 * @return SimpleTask|null if not a task
	 */
	public function processTask( ChecklistItem $check ): ?SimpleTask {
		if ( !$check->getId() ) {
			return null;
		}
		if ( empty( $check->getText() ) ) {
			return null;
		}
		$text = $check->getText();
		$mention = $this->parseMention( $text );
		if ( !$mention ) {
			return null;
		}
		$date = $this->parseDueDate( $text );
		$this->normalizeText( $text );
		return new SimpleTask( $check, $text, $mention, $date );
	}

	/**
	 * @param UserIdentity $user
	 *
	 * @return $this
	 */
	public function forUser( UserIdentity $user ): SimpleTaskManager {
		if ( !$user->isRegistered() ) {
			return $this;
		}
		$db = $this->loadBalancer->getConnection( ILoadBalancer::DB_REPLICA );
		// Users without an actor cannot have tasks; -1 never matches
		$this->userCondition[] = $this->actorNormalization->findActorId( $user, $db ) ?? -1;
		return $this;
	}

	/**
	 * @param Title $title
	 *
	 * @return $this
	 */
	public function forTitle( Title $title ): SimpleTaskManager {
		if ( !$title->exists() ) {
			return $this;
		}
		$this->conds['ci_page'] = $title->getArticleID();
		return $this;
	}

	/**
	 * @param int $namespace
	 *
	 * @return $this
	 */
	public function forNamespace( $namespace ): SimpleTaskManager {
		$this->namespaceCondition[] = $namespace;
		return $this;
	}

	/**
	 * @param string $id
	 *
	 * @return $this
	 */
	public function id( string $id ): SimpleTaskManager {
		$this->conds['st_check_id'] = $id;
		return $this;
	}

	/**
	 * @param bool $completed
	 *
	 * @return SimpleTaskManager
	 */
	public function completed( $completed = true ): SimpleTaskManager {
		$this->completedCondition[] = $completed ? 1 : 0;
		return $this;
	}

	/**
	 * @param DateTime $date
	 * @param string $operator
	 * @return SimpleTaskManager
	 */
	public function forDate( DateTime $date, ?string $operator = 'eq' ): SimpleTaskManager {
		$db = $this->loadBalancer->getConnection( ILoadBalancer::DB_REPLICA );
		// The format of timestamps depends on the database type
		$timestamp = $db->timestamp( $date->format( 'YmdHis' ) );
		switch ( $operator ) {
			case 'eq':
				$this->conds['st_duedate'] = $timestamp;
				break;
			case 'lt':
				$this->conds[] = $db->expr( 'st_duedate', '<=', $timestamp );
				break;
			case 'gt':
				$this->conds[] = $db->expr( 'st_duedate', '>=', $timestamp );
				break;
		}

		return $this;
	}

	/**
	 * @param IDatabase $db
	 * @return void
	 */
	private function formatConditions( IDatabase $db ) {
		if ( !empty( $this->userCondition ) ) {
			$this->conds['st_actor'] = $this->userCondition;
			$this->userCondition = [];
		}
		if ( !empty( $this->namespaceCondition ) ) {
			$this->conds[] = 'page_namespace IN (' . $db->makeList( $this->namespaceCondition ) . ')';
			$this->namespaceCondition = [];
		}
		if ( !empty( $this->completedCondition ) ) {
			$this->conds[] = 'st_completed IN (' . $db->makeList( $this->completedCondition ) . ')';
			$this->completedCondition = [];
		}
	}

	/**
	 * @param array|null $conds
	 *
	 * @return array
	 */
	public function query( ?array $conds = [] ): array {
		if ( !$this->isInitialized() ) {
			return [];
		}
		$db = $this->loadBalancer->getConnection( ILoadBalancer::DB_REPLICA );
		$this->formatConditions( $db );
		$conds = array_merge( $conds, $this->conds );

		$this->conds = [];
		$res = $db->select(
			[ 'simple_tasks', 'checklist_items', 'page', 'actor' ],
			[
				'st_check_id', 'st_actor', 'st_duedate', 'ci_page', 'st_text', 'st_completed', 'page_namespace',
				'actor_user', 'actor_name'
			],
			$conds,
			__METHOD__,
			[],
			[
				'checklist_items' => [ 'INNER JOIN', 'ci_id = st_check_id' ],
				'page' => [ 'INNER JOIN', 'page_id = ci_page' ],
				'actor' => [ 'INNER JOIN', 'actor_id = st_actor' ]
			]
		);
		$tasks = [];
		foreach ( $res as $row ) {
			$checklist = $this->checklistManager->getStore()->id( $row->st_check_id )->query();
			if ( empty( $checklist ) ) {
				continue;
			}
			$check = $checklist[0];
			$dueDate = DateTime::createFromFormat( 'YmdHis', wfTimestamp( TS_MW, $row->st_duedate ) );
			$tasks[] = new SimpleTask(
				$check,
				$row->st_text,
				$this->userFactory->newFromAnyId( $row->actor_user, $row->actor_name, $row->st_actor ),
				$dueDate ?: null,
			);
		}
		return $tasks;
	}

	/**
	 * @param SimpleTask $task
	 *
	 * @return bool
	 * @throws Exception
	 */
	public function persist( SimpleTask $task ): bool {
		if ( !$this->isInitialized() ) {
			return true;
		}

		$existing = $this->id( $task->getChecklistItem()->getId() )->query();
		if ( empty( $existing ) ) {
			$res = $this->insert( $task );
			if ( !$task->isCompleted() ) {
				$this->notify( $task );
			}
		} else {
			$res = $this->update( $task, $existing[0] );
			if ( $this->isAssigneeChanged( $task, $existing[0] ) ) {
				$this->notify( $task );
			}
		}

		$this->hookContainer->run( 'SimpleTasksPersistTask', [ $task ] );

		return $res;
	}

	/**
	 * @param RefreshTasks|null $maintenance
	 *
	 * @return void
	 * @throws Exception
	 */
	public function refreshAll( ?RefreshTasks $maintenance ) {
		if ( !$this->isInitialized() ) {
			return;
		}
		if ( $maintenance ) {
			$maintenance->outputText( "Refreshing all simple tasks...\n" );
		}
		$this->truncate();
		$checkboxes = $this->checklistManager->getStore()->query();
		if ( $maintenance ) {
			$maintenance->outputText( "Found " . count( $checkboxes ) . " checkboxes. Parsing tasks...\n" );
		}
		foreach ( $checkboxes as $checkbox ) {
			$task = $this->processTask( $checkbox );
			if ( !$task ) {
				continue;
			}
			$this->persist( $task );
		}
		if ( $maintenance ) {
			$maintenance->outputText( "Done!\n" );
		}
	}

	/**
	 * @param SimpleTask $task
	 *
	 * @throws Exception
	 */
	private function notify( SimpleTask $task ) {
		$text = $task->getText();
		$dueDate = $task->getDueDate();
		if ( $dueDate ) {
			$dueDate = $this->contentLanguage->userDate( $dueDate->format( 'YmdHis' ), $task->getUser() );
		}
		$taskNotification = new TaskEvent(
			$task->getChecklistItem()->getAuthor(),
			$task->getChecklistItem()->getPage(),
			$task->getUser(),
			$text,
			$dueDate
		);
		$this->notifier->emit( $taskNotification );
	}

	/**
	 * @param SimpleTask $task
	 * @param SimpleTask $existing
	 *
	 * @return bool
	 */
	private function isAssigneeChanged( SimpleTask $task, SimpleTask $existing ): bool {
		return $task->getUser()->getName() !== $existing->getUser()->getName();
	}

	/**
	 * @param SimpleTask $new
	 * @param SimpleTask $old
	 *
	 * @return bool
	 */
	private function update( SimpleTask $new, SimpleTask $old ): bool {
		if ( $old->getUser()->getId() !== $new->getUser()->getId() ) {
			// Asssignee changed
			$this->delete( $old->getChecklistItem() );
			return $this->insert( $new );
		}
		$dbw = $this->loadBalancer->getConnection( DB_PRIMARY );
		return $dbw->update(
			'simple_tasks',
			[
				'st_duedate' => $new->getDueDate() ? $dbw->timestamp( $new->getDueDate()->format( 'YmdHis' ) ) : null,
				'st_text' => $new->getText(),
				'st_completed' => $new->isCompleted() ? 1 : 0,
			],
			[ 'st_check_id' => $new->getChecklistItem()->getId() ],
			__METHOD__
		);
	}

	/**
	 * @param SimpleTask $task
	 *
	 * @return bool
	 */
	private function insert( SimpleTask $task ): bool {
		$dbw = $this->loadBalancer->getConnection( DB_PRIMARY );
		return $dbw->insert(
			'simple_tasks',
			[
				'st_check_id' => $task->getChecklistItem()->getId(),
				'st_user' => $task->getUser()->getId(),
				'st_actor' => $this->actorNormalization->acquireActorId( $task->getUser(), $dbw ),
				'st_duedate' => $task->getDueDate() ? $dbw->timestamp( $task->getDueDate()->format( 'YmdHis' ) ) : null,
				'st_text' => $task->getText(),
				'st_completed' => $task->isCompleted() ? 1 : 0,
			],
			__METHOD__
		);
	}

	/**
	 * @param ChecklistItem $item
	 *
	 * @return bool
	 */
	public function delete( ChecklistItem $item ): bool {
		if ( !$this->isInitialized() ) {
			return true;
		}
		$task = $this->processTask( $item );
		$dbw = $this->loadBalancer->getConnection( DB_PRIMARY );
		$res = $dbw->delete(
			'simple_tasks',
			[ 'st_check_id' => $item->getId() ],
			__METHOD__
		);

		if ( $res && $task instanceof SimpleTask ) {
			$this->hookContainer->run( 'SimpleTasksDeleteTask', [ $task ] );
		}

		return $res;
	}

	/**
	 * @return bool
	 */
	private function truncate(): bool {
		$dbw = $this->loadBalancer->getConnection( DB_PRIMARY );
		return $dbw->delete(
			'simple_tasks',
			'*',
			__METHOD__
		);
	}

	/**
	 * @param string &$line
	 *
	 * @return UserIdentity|null
	 */
	private function parseMention( string &$line ): ?UserIdentity {
		$mentions = $this->mentionParser->parse( $line );
		if ( empty( $mentions ) ) {
			return null;
		}
		$line = str_replace( $mentions[0]['text'], '', $line );
		return $mentions[0]['user'];
	}

	/**
	 * @param string &$line
	 *
	 * @return DateTime|null
	 */
	private function parseDueDate( string &$line ): ?DateTime {
		$dates = $this->dateTimeParser->parse( $line );
		if ( empty( $dates ) ) {
			return null;
		}
		$line = str_replace( $dates[0]['text'], '', $line );
		return $dates[0]['datetime'];
	}

	/**
	 * @param string &$text
	 *
	 * @return void
	 */
	private function normalizeText( string &$text ) {
		// Trim and remove any double spaces
		$text = trim( $text );
		$text = preg_replace( '/\s+/', ' ', $text );
	}

	/**
	 * @return bool
	 */
	private function isInitialized(): bool {
		return !defined( 'MEDIAWIKI_INSTALL' ) && !defined( 'MW_UPDATER' );
	}
}
