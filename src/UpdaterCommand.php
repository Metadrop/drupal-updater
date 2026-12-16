<?php

namespace DrupalUpdater;

use Composer\InstalledVersions;
use DrupalUpdater\Config\Config;
use DrupalUpdater\Config\ConfigInterface;
use DrupalUpdater\Config\Dependencies;
use DrupalUpdater\PackageIssue\PackageIssue;
use DrupalUpdater\PackageIssue\PackageIssueReport;
use DrupalUpdater\PostUpdate\PostUpdateDDQG;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Process\Exception\ProcessFailedException;
use Symfony\Component\Process\Process;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Helper\TableSeparator;

/**
 * Updates drupal modules and packages.
 */
class UpdaterCommand extends Command {

  /**
   * Timeout in seconds of the commands other than Composer.
   */
  const DEFAULT_TIMEOUT = 300;

  /**
   * Prints the output of the command.
   *
   * @var \Symfony\Component\Console\Output\OutputInterface
   */
  protected OutputInterface $output;

  /**
   * Updater configuration.
   *
   * @var \DrupalUpdater\Config\ConfigInterface
   */
  protected ConfigInterface $config;

  /**
   * List of packages to update.
   *
   * @var string[]
   */
  protected array $packagesToUpdate;

  /**
   * Full list of outdated packages.
   *
   * @var \stdClass[]
   */
  protected array $outdatedPackages = [];

  /**
   * Whether to print the full report of outdated packages.
   *
   * @var bool
   */
  protected bool $showFullReport = TRUE;

  /**
   * Package issues of the run, printed at its end.
   */
  protected PackageIssueReport $packageIssues;

  /**
   * Total number of direct packages successfully updated.
   *
   * @var int
   */
  protected int $updatedPackages = 0;

  /**
   * List of post-update processors.
   *
   * @var \DrupalUpdater\PostUpdate\PostUpdateInterface[]
   */
  protected array $postUpdateProcessors = [];

  /**
   * {@inheritdoc}
   */
  public function __construct(?string $name = NULL) {
    if (empty($name)) {
      $name = 'update';
    }
    parent::__construct($name);

    $this->postUpdateProcessors[] = new PostUpdateDDQG();
    $this->packageIssues = new PackageIssueReport();
  }

  /**
   * {@inheritdoc}
   */
  protected function configure(): void {
    $this->setHelp('Update composer packages.

Update includes:
  - Commit current configuration not exported (Drupal +8).
  - Identify updatable composer packages (outdated)
  - For each package try to update and commit it (recovers previous state if fails)');
    $this->addOption('config', 'c', InputOption::VALUE_REQUIRED, 'Configuration file', '.drupal-updater.yml');
    $this->addOption('environments', 'envs', InputOption::VALUE_OPTIONAL, 'List of drush aliases that are needed to update');
    $this->addOption('author', 'a', InputOption::VALUE_OPTIONAL, 'Git author');
    $this->addOption('security', 's', InputOption::VALUE_NEGATABLE, 'Choose to update only security packages');
    $this->addOption('dev', 'nd', InputOption::VALUE_NEGATABLE, 'Choose to update dev requirements.');
    $this->addOption('packages', 'pl', InputOption::VALUE_OPTIONAL, 'Comma separated list of packages to update');
    $this->addOption('limit', 'l', InputOption::VALUE_OPTIONAL, 'Maximum number of direct packages to update. It must be integer positive, set to 0 for no limit.');
    $this->addOption('consolidate-configuration', 'cc', InputOption::VALUE_NEGATABLE, 'If false, configuration will not be consolidated.');
    $this->addOption('with-dependencies', NULL, InputOption::VALUE_NONE, 'Update each package with its dependencies, except root requirements (default).');
    $this->addOption('with-all-dependencies', NULL, InputOption::VALUE_NONE, 'Update each package with all its dependencies, root requirements included.');
    $this->addOption('no-dependencies', NULL, InputOption::VALUE_NONE, 'Update each package without its dependencies.');
  }

  /**
   * {@inheritdoc}
   */
  protected function initialize(InputInterface $input, OutputInterface $output): void {
    $this->output = $output;
    $this->setupConfig($input->getOption('config'));
    $this->mapInputToConfiguration($input);
    $this->logConfiguration();
  }

  /**
   * Maps all the input data provided to the configuration.
   *
   * Anything passed to input can override configuration.
   *
   * @param \Symfony\Component\Console\Input\InputInterface $input
   *   Input.
   */
  protected function mapInputToConfiguration(InputInterface $input): void {
    if (!empty($input->getOption('environments'))) {
      $this->getConfiguration()->setEnvironments(explode(',', $input->getOption('environments')));
    }

    if (!empty($input->getOption('author'))) {
      $this->getConfiguration()->setAuthor($input->getOption('author'));
    }

    if (!empty($input->getOption('security'))) {
      $this->getConfiguration()->setOnlySecurities(TRUE);
    }
    elseif (!empty($input->getOption('no-security'))) {
      $this->getConfiguration()->setOnlySecurities(FALSE);
    }

    if (!empty($input->getOption('dev'))) {
      $this->getConfiguration()->setNoDev(FALSE);
    }
    elseif (!empty($input->getOption('no-dev'))) {
      $this->getConfiguration()->setNoDev(TRUE);
    }

    if (!empty($input->getOption('consolidate-configuration'))) {
      $this->getConfiguration()->setConsolidateConfiguration(TRUE);
    }
    elseif (!empty($input->getOption('no-consolidate-configuration'))) {
      $this->getConfiguration()->setConsolidateConfiguration(FALSE);
    }

    $this->mapDependenciesOption($input);

    $packages_to_update_parameter = $input->getOption('packages') ?? '';
    if (!empty($packages_to_update_parameter)) {
      $this->getConfiguration()->setPackages(explode(',', addslashes($packages_to_update_parameter)));
      $this->showFullReport = FALSE;
    }

    if (!empty($input->getOption('limit'))) {
      $limit = (int) $input->getOption('limit');
      if ($limit != $input->getOption('limit')) {
        throw new \InvalidArgumentException('Invalid limit ' . $input->getOption('limit') . '. It must be integer positive');
      }

      $this->getConfiguration()->setLimit($limit);
    }

    if (!empty($this->getConfiguration()->getPackages())) {
      $this->packagesToUpdate = $this->getConfiguration()->getPackages();
    }

  }

  /**
   * Maps the dependencies option to the configuration.
   *
   * @param \Symfony\Component\Console\Input\InputInterface $input
   *   Input.
   */
  protected function mapDependenciesOption(InputInterface $input): void {
    $options = [
      'with-all-dependencies' => Dependencies::All,
      'with-dependencies' => Dependencies::Indirect,
      'no-dependencies' => Dependencies::None,
    ];
    $given = array_filter($options, fn (string $option) => $input->getOption($option), ARRAY_FILTER_USE_KEY);
    if (count($given) > 1) {
      throw new \InvalidArgumentException('Only one of --with-dependencies, --with-all-dependencies and --no-dependencies can be used.');
    }

    if (!empty($given)) {
      $this->getConfiguration()->setDependencies(reset($given));
    }
  }

  /**
   * Show users what config will be applied to the current update.
   */
  protected function logConfiguration(): void {
    $this->printHeader1('SETUP');
    $this->output->writeln('Drupal web root found at ' . $this->findDrupalWebRoot());
    $this->output->writeln(sprintf('Environments: %s', implode(', ', $this->getConfiguration()->getEnvironments())));
    $this->output->writeln(sprintf('GIT author will be overriden with: %s', $this->getConfiguration()->getAuthor()));

    if ($this->getConfiguration()->onlyUpdateSecurities()) {
      $this->output->writeln('Only security updates will be done');
    }

    if ($this->getConfiguration()->noDev()) {
      $this->output->writeln("Dev packages won't be updated");
    }

    $this->output->writeln(sprintf('Dependencies: %s', $this->getConfiguration()->getDependencies()->value));

    if (!empty($this->getConfiguration()->getPackages())) {
      $this->output->writeln(sprintf('Selected packages: %s', implode(', ', $this->getConfiguration()->getPackages())));
      if (!empty($this->getConfiguration()->getLimit())) {
        $this->output->writeln(sprintf('Limit of %d direct packages ignored because a package list was provided', $this->getConfiguration()->getLimit()));
      }
    }
    elseif (!empty($this->getEffectiveLimit())) {
      $this->output->writeln(sprintf('Limit: %d direct packages', $this->getEffectiveLimit()));
    }

    $this->output->writeln('');
  }

  /**
   * {@inheritdoc}
   */
  protected function execute(InputInterface $input, OutputInterface $output) : int {
    $this->packageIssues = new PackageIssueReport();
    try {
      return $this->runUpdates();
    }
    finally {
      $this->showPackageIssues();
    }
  }

  /**
   * Run the existing update workflow while retaining issues on early exit.
   */
  protected function runUpdates(): int {
    $this->runCommand('cp composer.lock composer.drupalupdater.lock');
    $this->printSummary();
    $this->printHeader1('1. Consolidating configuration');

    if ($this->config->getConsolidateConfiguration()) {
      $this->consolidateConfiguration();
    }
    else {
      $this->output->writeln('Configuration consolidation skipped');
      $this->output->writeln('');
    }

    $this->printHeader1('2. Checking packages');

    if (!isset($this->packagesToUpdate) || empty($this->packagesToUpdate)) {
      $this->checkPackages();
    }
    else {
      $this->output->writeln(sprintf('Packages to update:'));
      $this->output->writeln(implode("\n", $this->packagesToUpdate));
    }
    $this->output->writeln('');
    $this->printHeader1('3. Updating packages');
    $this->updatePackages($this->packagesToUpdate);
    $this->printHeader1('4. Report');
    $this->showUpdatedPackages();

    if ($this->showFullReport) {
      $this->showPendingUpdates();
      $this->showObsoleteDrupalModules();
    }

    $this->cleanup();

    return 0;
  }

  /**
   * Loads the configuration from a file, or the defaults when it is missing.
   *
   * @param string $configuration_filepath
   *   Path to the configuration file.
   */
  protected function setupConfig(string $configuration_filepath): void {
    $this->output->writeln(sprintf('Selected configuration file: %s', $configuration_filepath));

    if (file_exists($configuration_filepath)) {
      $this->output->writeln(sprintf('Configuration file found at %s', $configuration_filepath));
      $config = Config::createFromConfigurationFile($configuration_filepath);
    }
    else {
      $this->output->writeln(sprintf('No configuration file found at %s. Using command line parameters.', $configuration_filepath));
      $config = new Config();
    }

    $this->setConfiguration($config);
  }

  /**
   * Sets the updater configuration.
   *
   * @param \DrupalUpdater\Config\ConfigInterface $config
   *   Configuration.
   */
  protected function setConfiguration(ConfigInterface $config): void {
    $this->config = $config;
  }

  /**
   * Gets the updater configuration.
   *
   * @return \DrupalUpdater\Config\ConfigInterface
   *   Configuration.
   */
  protected function getConfiguration() {
    return $this->config;
  }

  /**
   * Run a drush command.
   *
   * @param string $command
   *   Command to execute.
   * @param string[] $environments
   *   Environments where the command needs to be executed.
   *   If empty, it will be executed in the environments passed to the command.
   */
  protected function runDrushCommand(string $command, array $environments = []): void {
    if (empty($environments)) {
      $environments = $this->getConfiguration()->getEnvironments();
    }

    foreach ($environments as $environment) {
      $this->output->writeln(sprintf("Running drush %s on the \"%s\" environment.", $command, $environment));
      $this->runCommand(sprintf('drush %s %s', $environment, $command));
    }
  }

  /**
   * Runs a shell command.
   *
   * @param string $command
   *   Command.
   * @param int $timeout
   *   Timeout in seconds.
   * @param array<string, string> $environment
   *   Environment variables added to the inherited ones.
   *
   * @return \Symfony\Component\Process\Process
   *   It can be used to obtain the command output if needed.
   *
   * @throws \RuntimeException
   *   When the command fails.
   */
  protected function runCommand(string $command, int $timeout = self::DEFAULT_TIMEOUT, array $environment = []) {
    $process = Process::fromShellCommandline($command);
    $process->setTimeout($timeout);
    if ($environment !== []) {
      $process->setEnv($environment);
    }
    $process->run();
    if (!$process->isSuccessful()) {
      throw new \RuntimeException(sprintf('Error running "%s" command: %s', $command, $process->getErrorOutput()));
    }
    return $process;
  }

  /**
   * Runs Composer with the configured timeout.
   *
   * Every Composer call goes through here, so the timeout applies to all of
   * them, also to Composer's own subprocesses (COMPOSER_PROCESS_TIMEOUT).
   *
   * @param string $arguments
   *   Arguments after "composer", including any redirection or pipe.
   * @param int|null $limit
   *   Seconds after which the shell stops Composer and the rest of the
   *   pipeline goes on without its output; NULL for no limit.
   *
   * @return \Symfony\Component\Process\Process
   *   Process result.
   */
  protected function runComposer(string $arguments, ?int $limit = NULL) {
    $command = 'composer ' . $arguments;
    if ($limit !== NULL) {
      $command = sprintf('timeout %d %s', $limit, $command);
    }
    $timeout = $this->getConfiguration()->getComposerTimeout();
    return $this->runCommand($command, $timeout, ['COMPOSER_PROCESS_TIMEOUT' => (string) $timeout]);
  }

  /**
   * Get the no dev parameter.
   *
   * No dev parameter is only added if the --no-dev
   * argument is passed to the command.
   *
   * @return string
   *   The --no-dev parameter, or an empty string.
   */
  protected function getNoDevParameter() {
    return $this->getConfiguration()->noDev() ? '--no-dev' : '';
  }

  /**
   * Prints a summary listing what will be done in the script.
   */
  protected function printSummary(): void {
    $this->printHeader1('Summary');
    $this->output->writeln('1. Consolidating configuration');
    $this->output->writeln('2. Checking packages');
    $this->output->writeln('3. Updating packages');
    $this->output->writeln('4. Report');
    $this->output->writeln('');
  }

  /**
   * Consolidate configuration for all the environments.
   *
   * All the configuration that is changed is commited,
   * doing one commit per environment. This implies that
   * configuration must be consistent before running the command.
   */
  protected function consolidateConfiguration(): void {
    $this->runDrushCommand('cr');
    $this->runDrushCommand('cim -y');
    $this->output->writeln('');
    $this->output->writeln('');

    foreach ($this->getConfiguration()->getEnvironments() as $environment) {
      $this->output->writeln(sprintf('Consolidating %s environment', $environment));
      $this->runDrushCommand('cex -y', [$environment]);

      $changes = trim($this->runCommand('git status config -s')->getOutput());
      if (!empty($changes)) {
        $this->output->writeln("\nChanges done:\n");
        $git_status_output = trim($this->runCommand('git status config')->getOutput());
        $this->output->writeln("$git_status_output\n");
      }

      $this->runCommand(sprintf(
        'git add config && git commit -m "CONFIG - Consolidate current configuration on %s" --author="%s" -n || echo "No changes to commit"',
        $environment,
        $this->getConfiguration()->getAuthor(),
      ));
      $this->output->writeln('');
    }

    $this->runDrushCommand('cr');
    $this->runDrushCommand('cim -y');
    $this->output->writeln('');
  }

  /**
   * Check the packages that needs update.
   *
   * By default, all direct packages will be updated.
   * If security parameter is set, only security packages
   * will be updated.
   */
  protected function checkPackages(): void {
    if ($this->getConfiguration()->onlyUpdateSecurities()) {
      $package_list = $this->getPackagesWithAdvisories($this->getNoDevParameter());
    }
    else {
      $package_list = $this
        ->runComposer(sprintf('show --locked --outdated --name-only %s 2>/dev/null', $this->getNoDevParameter()))
        ->getOutput();
    }
    $package_list_massaged = $this->massagePackageList($package_list);
    $this->packagesToUpdate = $this->findDirectPackagesFromList($package_list_massaged);

    // Update core packages together if a core update is attempted.
    // Otherwise, there may be conflicts updating them separately.
    $drupal_packages = [
      'drupal/core',
      'drupal/core-recommended',
    ];

    if (!empty(array_intersect($drupal_packages, $this->packagesToUpdate))) {
      // Update core dependencies first.
      array_unshift($this->packagesToUpdate, 'drupal/core*');

      // Remove any packages that start with `drupal/core`.
      unset($this->packagesToUpdate['drupal/core']);
      $this->packagesToUpdate = array_filter($this->packagesToUpdate, function ($package) {
        return strpos($package, 'drupal/core-') !== 0;
      });
    }

    $this->output->writeln(implode("\n", $this->packagesToUpdate));
  }

  /**
   * Given a list of packages , find its direct packages.
   *
   * @param string[] $packages_list
   *   Packages list.
   *
   * @return string[]
   *   List of direct packages.
   *
   * @see UpdaterCommand::findDirectPackage()
   */
  protected function findDirectPackagesFromList(array $packages_list) {
    if (empty($packages_list)) {
      return [];
    }

    $direct_packages = $this->massagePackageList($this
      ->runComposer(sprintf('show --locked --direct --name-only %s 2>/dev/null', $this->getNoDevParameter()))
      ->getOutput());

    $direct_packages_found = array_intersect($packages_list, $direct_packages);

    $not_direct_packages = array_diff($packages_list, $direct_packages);

    foreach ($not_direct_packages as $package) {
      $direct_packages_found[] = $this->findDirectPackage($package, $direct_packages);
    }

    return array_unique($direct_packages_found);
  }

  /**
   * Find the direct package for a specific not direct dependency.
   *
   * If no direct package is found, consider the self package as direct. It is
   * a extreme use case where a too deep dependency is not found. For module
   * convenience, it is needed to consider package as direct so it can be
   * updated.
   *
   * @param string $package
   *   Package.
   * @param string[] $direct_packages
   *   List of direct packages.
   *
   * @return string
   *   The direct package.
   */
  protected function findDirectPackage(string $package, array $direct_packages) {
    $direct_package = $this->findPackageInPackageListCommand(sprintf("why %s --locked | awk '{print $1}'", $package), $direct_packages)
      // The recursive search can be very slow: it gets 2 seconds at most.
      ?? $this->findPackageInPackageListCommand(sprintf("why %s --locked -r | awk '{print $1}'", $package), $direct_packages, 2);

    return $direct_package ?? $package;
  }

  /**
   * Finds a package from a command that is present in a package list command.
   *
   * This is used to get direct apckages from not direct packages.
   *
   * @param string $arguments
   *   Composer arguments whose output is a list of packages.
   * @param string[] $package_list
   *   List of packages we want to look for.
   * @param int|null $limit
   *   Seconds after which Composer is stopped; NULL for no limit.
   *
   * @return string|null
   *   FIrst package from command that is present in package list.
   *
   * @see UpdaterCommand::findDirectPackage()
   */
  protected function findPackageInPackageListCommand(string $arguments, array $package_list, ?int $limit = NULL) {
    $package_list_output = array_filter(explode("\n", (string) trim($this->runComposer($arguments, $limit)
      ->getOutput())));
    foreach ($package_list_output as $package) {
      if (in_array($package, $package_list)) {
        return $package;
      }
    }

    return NULL;
  }

  /**
   * Masssages a list of packages.
   *
   * It converts a package list bash output into a package list array,
   * removing any element that is not a package and removing spaces.
   *
   * @param string $package_list
   *   List of packages coming from a bash command
   *   (s.e.: composer show --names-only).
   *
   * @return string[]
   *   List of packages. Example:
   *    - metadrop/drupal-updater
   *    - metadrop/drupal-artifact-builder
   */
  protected function massagePackageList(string $package_list) {
    $package_list = explode("\n", $package_list);
    $package_list = array_map(function ($package) {
      return trim($package);
    }, $package_list);
    return array_filter($package_list, function ($package) {
      return preg_match('/^([A-Za-z0-9_-]*\/[A-Za-z0-9_-]*)/', $package) === 1;
    });
  }

  /**
   * Updates the packages.
   *
   * @param string[] $package_list
   *   List of packages to update.
   */
  protected function updatePackages(array $package_list): void {
    $limit = $this->getEffectiveLimit();
    foreach ($package_list as $package) {
      if (!empty($limit) && $this->updatedPackages >= $limit) {
        $this->output->writeln(sprintf("Reached limit of %d direct packages, finishing...", $limit));
        $this->output->writeln('');
        break;
      }

      $this->updatePackage($package);
    }
  }

  /**
   * Gets the limit of direct packages to update in this run.
   *
   * The limit is ignored when a list of packages is provided, as the user
   * explicitly selected which packages must be updated.
   *
   * @return int|null
   *   The limit, or NULL when there is no limit.
   */
  protected function getEffectiveLimit() : ?int {
    if (!empty($this->getConfiguration()->getPackages())) {
      return NULL;
    }

    $limit = $this->getConfiguration()->getLimit();
    return !empty($limit) && $limit > 0 ? $limit : NULL;
  }

  /**
   * Gets the list of outdated packages.
   *
   * It calculates the outdated packages only the first time.
   *
   * @return \stdClass[]
   *   List of all outdated packages.
   */
  protected function getAllOutdatedPackages() {
    if (empty($this->outdatedPackages)) {
      $this->outdatedPackages = json_decode($this->runComposer('show --locked --outdated --format json')->getOutput())->locked;
    }
    return $this->outdatedPackages;
  }

  /**
   * Get an available update of a specific module.
   *
   * @param string $package_name
   *   Package name.
   *
   * @return object|null
   *   Available update information for the specific package.
   */
  protected function getAvailableUpdate(string $package_name) {
    $outdated_packages = $this->getAllOutdatedPackages();
    foreach ($outdated_packages as $package) {
      if ($package->name == $package_name && $package->version != $package->latest) {
        return $package;
      }
    }
    return NULL;
  }

  /**
   * Updates a specific package.
   *
   * After the command, all the modified files will be commited.
   *
   * When the package is a drupal module, the updates will be applied
   * and the configuration will be exported and commited.
   *
   * @param string $package
   *   PAckage to update.
   */
  protected function updatePackage(string $package): void {
    $this->printHeader2(sprintf('Updating: %s', $package));
    $before = $this->lockedPackageVersions();
    $state = new ComposerState();
    $required_tools = [];
    foreach (['vendor/bin/composer-lock-diff'] as $tool) {
      if (is_file($tool)) {
        $required_tools[] = $tool;
      }
    }
    try {
      $result = $this->runComposer(trim(sprintf('update %s %s', $package, $this->getConfiguration()->getDependencies()->composerOption())));
    }
    catch (\Exception $e) {
      $this->packageIssues->record(PackageIssue::composerFailure($package, $this->packageErrorReason($e), $before[$package] ?? NULL));
      $this->handleComposerUpdateErrors($e, $state, $required_tools);
      return;
    }

    $composer_lock_is_changed = (int) $this->runCommand('git status --porcelain composer.lock | wc -l')->getOutput() > 0;

    $available_update = $this->getAvailableUpdate($package);
    if (!empty($available_update) && !empty($available_update->latest) && !$composer_lock_is_changed) {
      $this->output->writeln(sprintf("Package %s has an update available to %s version. Due to composer.json constraints, it hasn't been updated.\n", $package, $available_update->latest));
      // The cached outdated list may describe a version changed earlier in
      // the run. Do not add a constraint if the locked package is now current.
      if (($before[$package][0] ?? NULL) !== $available_update->latest) {
        $this->packageIssues->record(PackageIssue::unchangedLock($package, $available_update->latest, $before[$package] ?? NULL));
      }

      $this->output->writeln(sprintf(
        'For more information, run: composer require %s -W --dry-run',
        escapeshellarg($package . ':' . $available_update->latest)
      ), OutputInterface::OUTPUT_RAW);

      $error_output = trim($result->getOutput());
      $valid_errors = [
        'but it conflicts with your root composer.json require',
        'Your requirements could not be resolved to an installable set of packages.',
      ];

      foreach ($valid_errors as $error) {
        if (str_contains($error_output, $error)) {
          $this->output->writeln("\n$error_output");
        }
      }

    }

    if (!$composer_lock_is_changed) {
      if (empty($available_update)) {
        $this->output->writeln(sprintf("There aren't available updates for %s package.\n", $package));
      }
      return;
    }

    $this->runCommand('git add composer.json composer.lock');

    if ($this->isDrupalExtension($package)) {
      try {
        $this->runCommand(sprintf('git add %s', $this->findDrupalWebRoot()));
        $this->runDrushCommand('cr');
        $this->runDrushCommand('updb -y');
        if ($this->config->getConsolidateConfiguration()) {
          $this->runDrushCommand('cex -y');
          $this->output->writeln('');
          $this->runCommand('git add config');
        }
      }
      catch (\Exception $e) {
        $this->packageIssues->record(PackageIssue::drushFailure($package, $this->packageErrorReason($e), $before[$package] ?? NULL));
        $this->handlePackageUpdateErrors($e);
        return;
      }

    }

    $composerLockDiff = $this->getComposerLockDiffJsonDecoded();
    foreach ($this->postUpdateProcessors as $processor) {
      $processor->execute($package, $composerLockDiff, $this->output);
    }

    $updated_packages = trim($this->runCommand('composer-lock-diff')->getOutput());
    if (!empty($updated_packages)) {
      $this->output->writeln("Updated packages:");
      $this->output->writeln("$updated_packages\n");
    }

    $commit_message = $this->calculateModuleUpdateCommitMessage($package);

    $this->runCommand(sprintf('git commit -m "%s" -m "%s" --author="%s" -n', $commit_message, $updated_packages, $this->getConfiguration()->getAuthor()));
    $this->updatedPackages++;
    $changed_packages = array_keys(($composerLockDiff['changes'] ?? []) + ($composerLockDiff['changes-dev'] ?? []));
    $this->packageIssues->resolveChanged($changed_packages, $this->lockedPackageVersions());

  }

  /**
   * Finds the Drupal root.
   *
   * Drupal root standard is web, but there are other projects where the path
   * is docroot, and another complex structures that requires changing the
   * root folder.
   *
   * @return string|null
   *   Drupal root, or NULL when it is not found.
   */
  protected function findDrupalWebRoot(): ?string {
    $core = InstalledVersions::isInstalled('drupal/core') ? InstalledVersions::getInstallPath('drupal/core') : NULL;
    $root = $core !== NULL ? realpath($core . '/../') : FALSE;
    if ($root !== FALSE) {
      return $root;
    }

    foreach (['web', 'docroot', 'public_html'] as $folder) {
      if (!is_link($folder) && is_dir($folder)) {
        return $folder;
      }
    }

    return NULL;
  }

  /**
   * Calculate the commit message.
   *
   * Commit message is different depending on what have changed
   * so that at a first glance developers may know what
   * happened to the module.
   *
   * Changes can be:
   *   - Package.
   *   - Dependencies.
   *   - Configuration.
   *
   * @param string $package
   *   Package name.
   *
   * @return string
   *   Format: UPDATE - <package>: (package)(, dependencies)(, configuration
   *   changes).
   */
  protected function calculateModuleUpdateCommitMessage(string $package) {

    $changes = [];
    $composer_lock_diff = $this->getComposerLockDiffJsonDecoded();
    if ($this->isPackageUpdated($package, $composer_lock_diff)) {
      [$package_update_from, $package_update_to] = $this->getPackageUpdate($package, $composer_lock_diff);
      $changes[] = sprintf('package (%s -> %s)', $package_update_from, $package_update_to);
    }

    if ($this->areDependenciesUpdated($package, $composer_lock_diff)) {
      $changes[] = 'dependencies';
    }

    if ($this->isConfigurationChanged()) {
      $changes[] = 'configuration changes';
    }

    if (empty($changes)) {
      $changes[] = 'other';
    }

    return sprintf('UPDATE - %s: %s', $package, implode(', ', $changes));
  }

  /**
   * Gets package update information.
   *
   * @param string $package_name
   *   Package name.
   * @param array<string, mixed> $composer_lock_diff
   *   Composer lock diff.
   *
   * @return string[]
   *   Data indicating what has been updated.
   */
  protected function getPackageUpdate(string $package_name, array $composer_lock_diff) {
    return $composer_lock_diff['changes'][$package_name] ?? $composer_lock_diff['changes-dev'][$package_name] ?? [];
  }

  /**
   * Check package has been updated.
   *
   * @param string $package_name
   *   Package name.
   * @param array<string, mixed> $composer_lock_diff
   *   Composer lock diff.
   *
   * @return bool
   *   TRUE when the package is updated.
   */
  protected function isPackageUpdated(string $package_name, array $composer_lock_diff) {
    return !empty($this->getPackageUpdate($package_name, $composer_lock_diff));
  }

  /**
   * Check package dependencies has been updated.
   *
   * @param string $package_name
   *   Package name.
   * @param array<string, mixed> $composer_lock_diff
   *   Composer lock diff.
   *
   * @return bool
   *   TRUE when any dependency that isn't the package has changed.
   */
  protected function areDependenciesUpdated(string $package_name, array $composer_lock_diff) {
    if (isset($composer_lock_diff['changes'][$package_name])) {
      unset($composer_lock_diff['changes'][$package_name]);
    }

    if (isset($composer_lock_diff['changes-dev'][$package_name])) {
      unset($composer_lock_diff['changes-dev'][$package_name]);
    }
    return !empty($composer_lock_diff['changes']) || !empty($composer_lock_diff['changes-dev']);
  }

  /**
   * Checks that the configuration has changed.
   *
   * @return bool
   *   TRUE when the configuration has changed.
   */
  protected function isConfigurationChanged() {
    return ((int) trim($this->runCommand('git status -s config | wc -l')->getOutput())) > 0;
  }

  /**
   * Get composer lock diff decoded.
   *
   * @return array<string, mixed>
   *   Associative composer lock diff.
   */
  protected function getComposerLockDiffJsonDecoded() {
    return json_decode(
      trim($this->runCommand('composer-lock-diff --json')->getOutput()),
      TRUE,
    );
  }

  /**
   * Restore dependencies after a failed Composer update.
   *
   * @param \Exception $e
   *   Original update failure.
   * @param \DrupalUpdater\ComposerState $state
   *   Working Composer files immediately before the update.
   * @param string[] $required_tools
   *   Updater executables present before the update.
   *
   * @throws \RuntimeException
   *   If recovery cannot restore consistent dependencies and required tools.
   */
  protected function handleComposerUpdateErrors(\Exception $e, ComposerState $state, array $required_tools): void {
    $this->output->writeln("\n!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!");
    $error_ouput = $e instanceof ProcessFailedException ? $e->getProcess()->getErrorOutput() : $e->getMessage();
    $this->output->writeln($error_ouput);
    $this->output->writeln('Updating package FAILED: recovering previous state.');
    $this->output->writeln('!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!');
    try {
      $state->restore();
      if ($state->isVendorChanged()) {
        // Reinstall what the restored lock says, without repeating project
        // scripts. Composer plugins may still execute.
        $this->runComposer('install --no-interaction --no-progress --no-scripts');
        foreach ($required_tools as $tool) {
          if (!is_file($tool)) {
            throw new \RuntimeException('Required updater executable missing: ' . $tool);
          }
        }
      }
    }
    catch (\Exception $recovery_error) {
      throw new \RuntimeException('Composer recovery failed; stopping to avoid inconsistent dependencies: ' . $recovery_error->getMessage(), 0, $recovery_error);
    }
  }

  /**
   * Preserve the existing error handler for the separate Drush update path.
   *
   * @param \Exception $e
   *   Update failure.
   */
  protected function handlePackageUpdateErrors(\Exception $e): void {
    $this->output->writeln("\n!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!");
    $error_ouput = $e instanceof ProcessFailedException ? $e->getProcess()->getErrorOutput() : $e->getMessage();
    $this->output->writeln($error_ouput);
    $this->output->writeln('Updating package FAILED: recovering previous state.');
    $this->output->writeln('!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!');
    $this->runCommand('git checkout composer.json composer.lock');
  }

  /**
   * Gets the error output of a failed package update, or its message.
   */
  protected function packageErrorReason(\Exception $e): string {
    $reason = $e instanceof ProcessFailedException ? trim($e->getProcess()->getErrorOutput()) : $e->getMessage();
    return $reason !== '' ? $reason : $e->getMessage();
  }

  /**
   * Gets a fingerprint of each locked package, to tell when it changes.
   *
   * Best effort: an unreadable lock gives no fingerprints rather than an
   * error, so it never interrupts an update or its recovery.
   *
   * @return array<string, array<int, string|null>>
   *   Version and source and dist references, keyed by package name.
   */
  protected function lockedPackageVersions(): array {
    $contents = is_readable('composer.lock') ? file_get_contents('composer.lock') : FALSE;
    $lock = json_decode($contents === FALSE ? '' : $contents, TRUE);
    $versions = [];
    if (!is_array($lock)) {
      return $versions;
    }
    foreach (array_merge((array) ($lock['packages'] ?? []), (array) ($lock['packages-dev'] ?? [])) as $package) {
      if (!is_array($package) || !isset($package['name'], $package['version']) || !is_string($package['name']) || !is_string($package['version'])) {
        continue;
      }
      $versions[$package['name']] = [
        $package['version'],
        $package['source']['reference'] ?? NULL,
        $package['dist']['reference'] ?? NULL,
      ];
    }
    return $versions;
  }

  /**
   * Prints the package update issues collected during the run.
   */
  protected function showPackageIssues(): void {
    if ($this->packageIssues->isEmpty()) {
      return;
    }
    $this->printHeader1('Package update issues');
    foreach ($this->packageIssues->lines() as $line) {
      $this->output->writeln($line, OutputInterface::OUTPUT_RAW);
    }
  }

  /**
   * Gets the packages with security advisories, one name per line.
   *
   * @param string $no_dev_parameter
   *   The --no-dev option, or an empty string to include dev packages.
   *
   * @return string
   *   Package names, sorted and without duplicates.
   */
  protected function getPackagesWithAdvisories(string $no_dev_parameter = ''): string {
    // "cut -d:" keeps the space after "Package:"; sed removes it.
    return $this->runComposer(sprintf(
      'audit --locked %s --format plain 2>&1 | grep ^Package | cut -f2 -d: | sed "s/^ *//" | sort -u',
      $no_dev_parameter,
    ))->getOutput();
  }

  /**
   * Shows all the pending updates.
   */
  protected function showPendingUpdates(): void {

    if ($this->getConfiguration()->onlyUpdateSecurities()) {
      $this->printHeader2('Not Updated Securities:');
      $this->showPendingUpdateResult(
        $this->getPackagesWithAdvisories(),
        'No pending security updates found.'
      );

    }
    else {
      $this->printHeader2('Not Updated Packages (Direct):');
      $this->showPendingUpdateResult(
        $this->runComposer('show --locked --outdated --direct')->getOutput(),
        'No pending direct package updates found.'
      );

      $this->output->writeln('');
      $this->printHeader2('Not Updated Packages (ALL):');
      $this->showPendingUpdateResult(
        $this->runComposer('show --locked --outdated')->getOutput(),
        'No pending package updates found.'
      );

      $this->output->writeln('');
      $this->printHeader2('Not Updated Securities (ALL):');
      $this->showPendingUpdateResult(
        trim($this->getPackagesWithAdvisories()),
        'No pending security updates found.'
      );
      $this->output->writeln("");
    }
  }

  /**
   * Print an explicit message instead of leaving an empty report category.
   */
  protected function showPendingUpdateResult(string $result, string $empty_message): void {
    $this->output->writeln(trim($result) === '' ? $empty_message : $result);
  }

  /**
   * Show updated packages.
   */
  protected function showUpdatedPackages(): void {
    $updated_packages = $this->runCommand('composer-lock-diff  --from composer.drupalupdater.lock --to composer.lock')->getOutput();
    if (!empty($updated_packages)) {
      $this->output->writeln(
        trim($updated_packages),
      );
    }
    else {
      $this->output->writeln("No packages have been updated\n");
    }
  }

  /**
   * Shows all the drupal modules that are obsolete.
   */
  protected function showObsoleteDrupalModules(): void {
    $this->printHeader2('Unsupported Drupal modules:');

    $unsupported_modules_list = [];
    foreach ($this->getConfiguration()->getEnvironments() as $environment) {
      try {
        $unsupported_modules = json_decode(trim($this
          ->runCommand(sprintf('drush %s php-script %s/../scripts/unsupported-modules.php', $environment, __DIR__))
          ->getOutput()));
        foreach ($unsupported_modules as $unsupported_module) {
          $unsupported_module = (array) $unsupported_module;
          if (!isset($unsupported_modules_list[$unsupported_module['project_name']])) {
            $unsupported_modules_list[$unsupported_module['project_name']] = $unsupported_module;
          }
          $unsupported_modules_list[$unsupported_module['project_name']]['environments'][] = $environment;
        }
      }
      catch (\RuntimeException $exception) {
        $this->output->writeln('');
        $this->output->write($exception->getMessage());
      }
    }

    $unsupported_modules_list = array_values(array_map(function ($unsupported_module) {
      $unsupported_module['environments'] = implode("\n", $unsupported_module['environments']);
      return array_values($unsupported_module);
    }, $unsupported_modules_list));

    if (!empty($unsupported_modules_list)) {
      $unsupported_modules_list_table_rows = [];
      foreach ($unsupported_modules_list as $unsupported_module_info) {
        $unsupported_modules_list_table_rows[] = $unsupported_module_info;
        $unsupported_modules_list_table_rows[] = new TableSeparator();
      }
      $fixed_drupal_advisories_table = new Table($this->output);
      $fixed_drupal_advisories_table->setHeaders(['Module', 'Current version', 'Recommended version', 'Environment(s)']);

      array_pop($unsupported_modules_list_table_rows);
      $fixed_drupal_advisories_table->setRows($unsupported_modules_list_table_rows);
      $fixed_drupal_advisories_table->render();
    }
    else {
      $this->output->writeln('No obsolete modules have been found. Perhaps Update module is not installed?');
    }
  }

  /**
   * Cleanup the residual files.
   */
  protected function cleanup(): void {
    $this->runCommand('rm composer.drupalupdater.lock');
  }

  /**
   * Checks that the package is a drupal extension.
   *
   * By drupal extension we mean:
   *   - Module
   *   - Theme
   *   - Library
   *   - Drush command package.
   *
   * @param string $package
   *   Package.
   *
   * @return bool
   *   TRUE when the package is a drupal extension.
   */
  protected function isDrupalExtension(string $package) {
    $package_type = $this->runComposer(sprintf("show %s | grep ^type | awk '{print $3}'", $package))->getOutput();
    return $package_type != 'drupal-library' && str_starts_with($package_type, 'drupal');
  }

  /**
   * Print a primary header.
   *
   * @param string $text
   *   Header text.
   */
  protected function printHeader1(string $text): void {
    $this->output->writeln(sprintf("// %s //\n", strtoupper($text)));
  }

  /**
   * Prints a secondary header.
   *
   * @param string $text
   *   Header text.
   */
  protected function printHeader2(string $text): void {
    $this->output->writeln(sprintf("/// %s ///\n", $text));
  }

}
