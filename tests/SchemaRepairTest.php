<?php

namespace ProcessWire;

/**
 * The module repairs what an upgrade ProcessWire never ran would have done
 * (EmailService::ensureLogSchema(), EmailService::getTemplatePath()).
 *
 * The outdated log table is a TEMPORARY table of the same name: it hides the real
 * table for this connection only, so the real table is never touched. Adding the
 * column (ALTER TABLE) ends the test transaction; nothing is written before it, and
 * the temporary table is dropped afterwards.
 */
final class SchemaRepairTest extends TestCase
{
	private bool $outdatedTable = false;

	protected function tearDown(): void
	{
		if ($this->outdatedTable) {
			$this->wire()->database->exec("DROP TEMPORARY TABLE IF EXISTS `" . EmailService::logTable . "`");
			$this->outdatedTable = false;
		}
		parent::tearDown();
	}

	/** The log table as created before 2.4.0: without the column `language`. */
	private function useOutdatedLogTable(): void
	{
		$this->wire()->database->exec("
			CREATE TEMPORARY TABLE `" . EmailService::logTable . "` (
				`id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
				`to_email`   VARCHAR(255) NOT NULL DEFAULT '',
				`from_email` VARCHAR(255) NOT NULL DEFAULT '',
				`subject`    VARCHAR(255) NOT NULL DEFAULT '',
				`template`   VARCHAR(128) NOT NULL DEFAULT '',
				`body_html`  MEDIUMTEXT   NULL,
				`body_text`  MEDIUMTEXT   NULL,
				`status`     ENUM('sent','failed') NOT NULL DEFAULT 'sent',
				`created`    INT UNSIGNED NOT NULL,
				PRIMARY KEY (`id`)
			) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
		");
		$this->outdatedTable = true;
		$this->assertFalse($this->hasLanguageColumn());
	}

	private function hasLanguageColumn(): bool
	{
		$stmt = $this->wire()->database->prepare("SHOW COLUMNS FROM `" . EmailService::logTable . "` LIKE 'language'");
		$stmt->execute();
		$exists = (bool) $stmt->fetch();
		$stmt->closeCursor();
		return $exists;
	}

	/* ***** Log table *** */

	public function testACurrentTableIsLeftAloneAndKeepsTheTransaction(): void
	{
		$this->assertSame([], $this->service()->ensureLogSchema());
		$this->assertTrue($this->wire()->database->inTransaction(), 'No DDL, so the transaction is still running');
	}

	public function testOnlyMissingTablesAndColumnsCountAsSchemaErrors(): void
	{
		$error = function(string $state): \PDOException {
			$e = new \PDOException("SQLSTATE[$state]");
			$e->errorInfo = [$state, 0, ''];
			return $e;
		};

		$this->assertTrue($this->callMethod($this->service(), 'isLogSchemaError', [$error('42S02')]), 'Table not found');
		$this->assertTrue($this->callMethod($this->service(), 'isLogSchemaError', [$error('42S22')]), 'Column not found');
		$this->assertFalse($this->callMethod($this->service(), 'isLogSchemaError', [$error('23000')]), 'Constraint violation');
		$this->assertFalse($this->callMethod($this->service(), 'isLogSchemaError', [$error('HY000')]), 'General error');
	}

	public function testSendingRepairsAnOutdatedTableAndLogsTheMail(): void
	{
		$this->useOutdatedLogTable();

		$this->assertTrue($this->service()->send(['to' => 'repair@phpunit.test', 'template' => 'basic']));

		$this->assertTrue($this->hasLanguageColumn());
		$rows = $this->logRows();
		$this->assertCount(1, $rows, 'The mail is logged on the second try');
		$this->assertSame('repair@phpunit.test', $rows[0]['to_email']);
		$this->assertStringContainsString("column 'language' added", implode("\n", $this->logLines));
		$this->assertStringNotContainsString('failed', implode("\n", $this->logLines));
	}

	public function testOpeningTheLogRepairsAnOutdatedTable(): void
	{
		$this->useOutdatedLogTable();

		$this->process()->init();

		$this->assertTrue($this->hasLanguageColumn());
	}

	/* ***** Template path *** */

	public function testATemplatePathFromBefore250IsStillFound(): void
	{
		$service = $this->service();
		$expected = $service->getTemplatePath();

		// < 2.5.0 the path was relative to /site/templates/ (here: the fixtures)
		$service->templatePath = 'email/';
		$this->assertSame($expected, $service->getTemplatePath());
	}

	public function testAMissingTemplatePathStaysAsConfigured(): void
	{
		$service = $this->service();
		$service->templatePath = 'site/templates/does-not-exist/';
		$this->assertSame($this->wire()->config->paths->root . 'site/templates/does-not-exist/', $service->getTemplatePath());
	}
}
