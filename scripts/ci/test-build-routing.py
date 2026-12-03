#!/usr/bin/env python3
"""Behavior and trust contracts for GitHub build routing and test selection."""

from __future__ import annotations

import json
import os
import re
import shutil
import subprocess
import sys
import tempfile
import textwrap
import unittest
import xml.etree.ElementTree as ET
from unittest.mock import patch
from pathlib import Path


ROOT = Path(__file__).resolve().parents[2]
BUILD_WORKFLOW = ROOT / ".github/workflows/php.yml"
RELEASE_VERIFICATION_WORKFLOW = ROOT / ".github/workflows/release-verification.yml"
FEATURE_SHARD_VERIFIER = ROOT / "scripts/ci/verify-feature-shards.php"
FEATURE_SHARD_SPLITTER = ROOT / "scripts/ci/split-feature-tests.php"
PR_TEST_SELECTOR = ROOT / "scripts/ci/select-pr-tests.php"


def workflow_job_source(source: str, name: str) -> str:
    marker = f"  {name}:\n"
    if marker not in source:
        raise AssertionError(f"workflow does not define the {name} job")
    job = source.split(marker, 1)[1]
    next_job = re.search(r"(?m)^  [a-z][a-z0-9-]*:\s*$", job)
    return job if next_job is None else job[: next_job.start()]


def workflow_job_needs(source: str, name: str) -> list[str]:
    job = workflow_job_source(source, name)
    needs = re.search(r"(?m)^ {4}needs:[ \t]*(.*)$", job)

    if needs is None:
        return []

    inline = needs.group(1).strip()
    if inline:
        if inline.startswith("[") and inline.endswith("]"):
            return [
                dependency.strip().strip("'\"")
                for dependency in inline[1:-1].split(",")
                if dependency.strip()
            ]

        return [inline.strip("'\"")]

    dependencies = []
    for line in job[needs.end() :].splitlines():
        dependency = re.match(r"^ {4}(?: {2})?-\s+(['\"]?)([a-z0-9-]+)\1\s*$", line)
        if dependency:
            dependencies.append(dependency.group(2))
            continue
        if line.strip():
            break

    return dependencies


def workflow_job_ancestors(source: str, name: str) -> set[str]:
    ancestors = set()
    pending = workflow_job_needs(source, name)

    while pending:
        dependency = pending.pop()
        if dependency in ancestors:
            continue
        ancestors.add(dependency)
        pending.extend(workflow_job_needs(source, dependency))

    return ancestors


class FeatureShardRoutingTest(unittest.TestCase):
    known_features = [
        "tests/Feature/SmokeDurableDispatchTest.php",
        "tests/Feature/SmokeSignalUpdateTest.php",
        "tests/Feature/SmokeQueryReplayTest.php",
        "tests/Feature/SmokePersistedPayloadTest.php",
    ]
    # Enough profiled files for every MySQL feature shard (30) to receive one.
    filler_features = [
        "tests/Feature/FillerOneTest.php",
        "tests/Feature/FillerTwoTest.php",
        "tests/Feature/FillerThreeTest.php",
        "tests/Feature/FillerFourTest.php",
        "tests/Feature/FillerFiveTest.php",
        "tests/Feature/FillerSixTest.php",
        "tests/Feature/FillerSevenTest.php",
        "tests/Feature/FillerEightTest.php",
        "tests/Feature/FillerNineTest.php",
        "tests/Feature/FillerTenTest.php",
        "tests/Feature/FillerElevenTest.php",
        "tests/Feature/FillerTwelveTest.php",
        "tests/Feature/FillerThirteenTest.php",
        "tests/Feature/FillerFourteenTest.php",
        "tests/Feature/FillerFifteenTest.php",
        "tests/Feature/FillerSixteenTest.php",
        "tests/Feature/FillerSeventeenTest.php",
        "tests/Feature/FillerEighteenTest.php",
        "tests/Feature/FillerNineteenTest.php",
        "tests/Feature/FillerTwentyTest.php",
        "tests/Feature/FillerTwentyOneTest.php",
        "tests/Feature/FillerTwentyTwoTest.php",
        "tests/Feature/FillerTwentyThreeTest.php",
        "tests/Feature/FillerTwentyFourTest.php",
        "tests/Feature/FillerTwentyFiveTest.php",
        "tests/Feature/FillerTwentySixTest.php",
    ]
    unseen_feature = "tests/Feature/V2/UnprofiledFeatureTest.php"

    def setUp(self) -> None:
        self.temporary_directory = tempfile.TemporaryDirectory()
        self.root = Path(self.temporary_directory.name)

        for source in (
            BUILD_WORKFLOW,
            ROOT / ".github/workflows/public-boundary.yml",
            FEATURE_SHARD_VERIFIER,
            FEATURE_SHARD_SPLITTER,
            PR_TEST_SELECTOR,
            ROOT / "scripts/ci/coverage-mysql-php.sh",
        ):
            relative = source.relative_to(ROOT)
            destination = self.root / relative
            destination.parent.mkdir(parents=True, exist_ok=True)
            shutil.copy2(source, destination)

        smoke_methods = [
            "testDurableDispatch",
            "testSignalUpdateOrder",
            "testQueryReplay",
            "testPersistedPayload",
        ]
        for feature, method in zip(self.known_features, smoke_methods, strict=True):
            self.write(
                feature,
                "<?php\n"
                "final class FeatureFixture\n"
                "{\n"
                f"    public function {method}(): void {{}}\n"
                "}\n",
            )
        for feature in self.filler_features:
            self.write(feature, "<?php\nfinal class FillerFeatureTest {}\n")
        self.write(
            self.unseen_feature,
            "<?php\nfinal class UnprofiledFeatureTest {}\n",
        )
        self.write(
            "tests/Unit/QualificationContractTest.php",
            "<?php\n"
            "use PHPUnit\\Framework\\TestCase;\n"
            "final class QualificationContractTest extends TestCase {}\n",
        )

        profile = dict(
            zip(self.known_features, [40.0, 30.0, 20.0, 10.0], strict=True)
        )
        profile.update(dict.fromkeys(self.filler_features, 5.0))
        profile[self.unseen_feature] = 1.0
        self.write_json(
            ".github/feature-test-timings.json",
            {"mysql": profile, "postgresql": profile},
        )
        self.write_json(
            ".github/pr-test-selection.json",
            {
                "changed_feature_budget_seconds": 120,
                "unknown_feature_weight_seconds": 30,
                "unit_contracts": ["tests/Unit/QualificationContractTest.php"],
                "mysql_smoke": [
                    {
                        "behavior": behavior,
                        "file": feature,
                        "test": method,
                    }
                    for behavior, feature, method in zip(
                        [
                            "durable-dispatch",
                            "signal-update-order",
                            "query-replay",
                            "persisted-payload",
                        ],
                        self.known_features,
                        smoke_methods,
                        strict=True,
                    )
                ],
            },
        )
        self.write("changed-files.txt", f"{self.unseen_feature}\n")

    def tearDown(self) -> None:
        self.temporary_directory.cleanup()

    def write(self, relative: str, contents: str) -> None:
        path = self.root / relative
        path.parent.mkdir(parents=True, exist_ok=True)
        path.write_text(contents)

    def write_json(self, relative: str, document: object) -> None:
        self.write(relative, json.dumps(document, indent=2) + "\n")

    def run_php(
        self, script: str, *arguments: str, check: bool = True
    ) -> subprocess.CompletedProcess[str]:
        return subprocess.run(
            ["php", script, *arguments],
            cwd=self.root,
            check=check,
            capture_output=True,
            text=True,
        )

    def shard_assignments(self, profile: str) -> list[list[str]]:
        assignments = []

        count = 30 if profile == "mysql" else 17
        for shard in range(count):
            result = self.run_php(
                "scripts/ci/split-feature-tests.php",
                "--dir=tests/Feature",
                f"--shard={shard}",
                f"--shards={count}",
                "--weights=.github/feature-test-timings.json",
                f"--weight-profile={profile}",
            )
            assignments.append(result.stdout.splitlines())

        return assignments

    def test_missing_middle_or_last_mysql_report_cannot_pass_the_coverage_gate(self) -> None:
        workflow = self.root / ".github/workflows/php.yml"
        source = workflow.read_text()
        for shard in (6, 11, 12, 15):
            with self.subTest(shard=shard):
                report = f"        --clover=build/feature-coverage/mysql-shard-{shard}-coverage.xml\n"
                self.assertIn(report, source)
                workflow.write_text(source.replace(report, "", 1))
                verification = self.run_php("scripts/ci/verify-feature-shards.php", check=False)
                self.assertNotEqual(0, verification.returncode)
                self.assertIn("Coverage job is missing feature report merge input", verification.stderr)

    def test_timeout_diagnostics_must_retain_the_partial_execution_trace(self) -> None:
        launcher = self.root / "scripts/ci/coverage-mysql-php.sh"
        source = launcher.read_text()
        trace = next(line for line in source.splitlines(keepends=True) if "--log-events-text " in line)
        launcher.write_text(source.replace(trace, "", 1))

        verification = self.run_php("scripts/ci/verify-feature-shards.php", check=False)

        self.assertNotEqual(0, verification.returncode)
        self.assertIn("partial execution trace", verification.stderr)

    def test_coverage_aggregation_requires_its_pinned_php_container(self) -> None:
        workflow = self.root / ".github/workflows/php.yml"
        source = workflow.read_text()
        coverage = workflow_job_source(source, "coverage")
        image = next(line for line in coverage.splitlines() if "docker.io/library/php:" in line)
        ratchet = "    - name: Enforce the v2 coverage ratchet\n"
        invalid_jobs = {
            "mutable image": coverage.replace(image, image.split("@sha256:", 1)[0], 1),
            "unbound installer": coverage.replace(ratchet, "    - uses: shivammathur/setup-php@v2\n\n" + ratchet, 1),
        }
        for mutation, invalid in invalid_jobs.items():
            with self.subTest(mutation=mutation):
                workflow.write_text(source.replace(coverage, invalid, 1))
                verification = self.run_php("scripts/ci/verify-feature-shards.php", check=False)
                self.assertNotEqual(0, verification.returncode)
                self.assertIn("digest-pinned offline PHP container", verification.stderr)

    def test_external_coverage_consumers_require_all_mysql_reports(self) -> None:
        workflow = self.root / ".github/workflows/php.yml"
        source = workflow.read_text()
        for shard in (11, 12, 15):
            for consumer, report in (
                ("Sonar", f"          build/feature-coverage/mysql-shard-{shard}-coverage.xml\n"),
                ("Codecov", f",./build/feature-coverage/mysql-shard-{shard}-coverage.xml"),
            ):
                with self.subTest(shard=shard, consumer=consumer):
                    self.assertIn(report, source)
                    workflow.write_text(source.replace(report, "", 1))
                    verification = self.run_php("scripts/ci/verify-feature-shards.php", check=False)
                    self.assertNotEqual(0, verification.returncode)
                    self.assertIn(f"missing {consumer} feature report input", verification.stderr)

    def test_unprofiled_feature_enters_pull_request_and_target_branch_suites(
        self,
    ) -> None:
        timing_profile = self.root / ".github/feature-test-timings.json"
        original_profile = timing_profile.read_bytes()

        # A feature file without a measured weight fails verification, so a
        # new slow suite rebalances the shards in its own pull request.
        unweighted = json.loads(original_profile)
        for profile in ("mysql", "postgresql"):
            del unweighted[profile][self.unseen_feature]
        self.write_json(".github/feature-test-timings.json", unweighted)
        refused = self.run_php("scripts/ci/verify-feature-shards.php", check=False)
        self.assertNotEqual(0, refused.returncode)
        self.assertIn(
            f"has no timing weight for: [{self.unseen_feature}]",
            refused.stderr,
        )

        # The splitter and the pull-request selection still place an
        # unweighted file deterministically, without rewriting the profile.
        unweighted_profile = timing_profile.read_bytes()

        for profile in ("mysql", "postgresql"):
            with self.subTest(profile=profile):
                first = self.shard_assignments(profile)
                second = self.shard_assignments(profile)
                represented = [file for shard in first for file in shard]

                self.assertEqual(first, second)
                self.assertCountEqual(
                    self.known_features + self.filler_features + [self.unseen_feature],
                    represented,
                )
                self.assertEqual(1, represented.count(self.unseen_feature))
                unseen_shard = next(shard for shard in first if self.unseen_feature in shard)
                self.assertEqual(
                    self.unseen_feature,
                    unseen_shard[-1],
                    "known timings should remain authoritative for shard balance",
                )

        selection = self.run_php(
            "scripts/ci/select-pr-tests.php",
            "--config=.github/pr-test-selection.json",
            "--weights=.github/feature-test-timings.json",
            "--weight-profile=mysql",
            "--changed-files=changed-files.txt",
            "--output-dir=pr-selection",
        )
        self.assertEqual("", selection.stdout)
        self.assertEqual(
            f"{self.unseen_feature}\n",
            (self.root / "pr-selection/mysql-changed-files.txt").read_text(),
        )
        self.assertIn(
            f"30.000 (conservative-default) {self.unseen_feature}",
            (self.root / "pr-selection/summary.txt").read_text(),
        )
        self.assertEqual(unweighted_profile, timing_profile.read_bytes())

    def select_for_changes(self, *changed: str) -> tuple[list[str], str]:
        self.write("changed-files.txt", "".join(f"{file}\n" for file in changed))
        self.run_php(
            "scripts/ci/select-pr-tests.php",
            "--config=.github/pr-test-selection.json",
            "--weights=.github/feature-test-timings.json",
            "--weight-profile=mysql",
            "--changed-files=changed-files.txt",
            "--output-dir=pr-selection",
        )

        return (
            (self.root / "pr-selection/mysql-changed-files.txt").read_text().splitlines(),
            (self.root / "pr-selection/summary.txt").read_text(),
        )

    def write_shared_helper_fixtures(self) -> None:
        self.write(
            "tests/Support/SharedScenarios.php",
            "<?php\nnamespace Tests\\Support;\n\n"
            "use Workflow\\V2\\Support\\HistoryImporter;\n\n"
            "trait SharedScenarios\n{\n"
            "    private function importer(): HistoryImporter { return new HistoryImporter(); }\n"
            "}\n",
        )
        self.write(
            "tests/Support/SharedScenariosExtra.php",
            "<?php\nnamespace Tests\\Support;\n\ntrait SharedScenariosExtra {}\n",
        )
        # A helper in the same namespace uses the trait without an import.
        self.write(
            "tests/Support/ScenarioRunner.php",
            "<?php\nnamespace Tests\\Support;\n\n"
            "final class ScenarioRunner\n{\n    use SharedScenarios;\n}\n",
        )
        self.write(
            "src/V2/Support/HistoryImporter.php",
            "<?php\nnamespace Workflow\\V2\\Support;\n\nfinal class HistoryImporter {}\n",
        )
        self.write(
            "src/V2/Support/Unreferenced.php",
            "<?php\nnamespace Workflow\\V2\\Support;\n\nfinal class Unreferenced {}\n",
        )
        features = {
            "tests/Feature/V2/TraitUserTest.php": (
                "use Tests\\Support\\SharedScenarios;\n\n"
                "final class TraitUserTest\n{\n    use SharedScenarios;\n}\n"
            ),
            "tests/Feature/V2/GroupImportUserTest.php": (
                "use Tests\\Support\\{ScenarioRunner, SharedScenarios as Scenarios};\n\n"
                "final class GroupImportUserTest\n{\n    use Scenarios;\n}\n"
            ),
            "tests/Feature/V2/RunnerUserTest.php": (
                "final class RunnerUserTest\n{\n"
                "    public function testRuns(): void { new \\Tests\\Support\\ScenarioRunner(); }\n"
                "}\n"
            ),
            "tests/Feature/V2/SimilarNameTest.php": (
                "use Tests\\Support\\SharedScenariosExtra;\n\n"
                "final class SimilarNameTest\n{\n"
                "    use SharedScenariosExtra;\n"
                "    // Mentions SharedScenarios only as text in another namespace.\n"
                "}\n"
            ),
            "tests/Feature/V2/DirectSourceUserTest.php": (
                "use Workflow\\V2\\Support\\HistoryImporter;\n\n"
                "final class DirectSourceUserTest\n{\n"
                "    public function testImports(): void { new HistoryImporter(); }\n"
                "}\n"
            ),
        }
        for file, body in features.items():
            self.write(file, "<?php\nnamespace Tests\\Feature\\V2;\n\n" + body)

    def test_changed_support_trait_selects_the_feature_tests_that_use_it(self) -> None:
        self.write_shared_helper_fixtures()

        selected, summary = self.select_for_changes("tests/Support/SharedScenarios.php")

        self.assertEqual(
            [
                "tests/Feature/V2/GroupImportUserTest.php",
                "tests/Feature/V2/TraitUserTest.php",
                "tests/Feature/V2/RunnerUserTest.php",
            ],
            selected,
        )
        self.assertIn(
            "30.000 (conservative-default) tests/Feature/V2/TraitUserTest.php"
            " (via tests/Support/SharedScenarios.php, 1 hop)",
            summary,
        )
        self.assertIn(
            "tests/Feature/V2/RunnerUserTest.php"
            " (via tests/Support/SharedScenarios.php, 2 hops)",
            summary,
        )
        self.assertNotIn("SimilarNameTest", summary)
        self.assertNotIn("DirectSourceUserTest", summary)

    def test_changed_source_class_selects_feature_tests_that_reference_it(self) -> None:
        self.write_shared_helper_fixtures()

        selected, _ = self.select_for_changes("src/V2/Support/HistoryImporter.php")

        # Direct references rank before references through test support.
        self.assertEqual(
            [
                "tests/Feature/V2/DirectSourceUserTest.php",
                "tests/Feature/V2/GroupImportUserTest.php",
                "tests/Feature/V2/TraitUserTest.php",
                "tests/Feature/V2/RunnerUserTest.php",
            ],
            selected,
        )

    def test_unrelated_change_selects_no_extra_feature_tests(self) -> None:
        self.write_shared_helper_fixtures()

        selected, summary = self.select_for_changes(
            "README.md",
            "docs/configuration.md",
            ".github/workflows/php.yml",
            "src/V2/Support/Unreferenced.php",
            "tests/Support/SharedScenariosMissing.php",
        )

        self.assertEqual([], selected)
        self.assertIn("changed_feature_candidates=0\n", summary)
        self.assertIn("changed_feature_selected_seconds=0.000\n", summary)

    def test_affected_feature_selection_stays_within_the_time_budget(self) -> None:
        self.write_shared_helper_fixtures()
        profile_path = ".github/feature-test-timings.json"
        document = json.loads((self.root / profile_path).read_text())
        document["mysql"].update(
            {
                self.unseen_feature: 70.0,
                "tests/Feature/V2/TraitUserTest.php": 40.0,
                "tests/Feature/V2/GroupImportUserTest.php": 45.0,
                "tests/Feature/V2/RunnerUserTest.php": 5.0,
            }
        )
        self.write_json(profile_path, document)

        selected, summary = self.select_for_changes(
            self.unseen_feature,
            "tests/Support/SharedScenarios.php",
        )

        # The directly changed test is selected first, then the cheapest
        # direct trait user. The next direct user would exceed 120 s, so it
        # is omitted while the cheaper transitive user still fits.
        self.assertEqual(
            [
                self.unseen_feature,
                "tests/Feature/V2/TraitUserTest.php",
                "tests/Feature/V2/RunnerUserTest.php",
            ],
            selected,
        )
        self.assertIn("changed_feature_selected_seconds=115.000\n", summary)
        self.assertIn("changed_feature_omitted=1\n", summary)
        omitted = summary.split("changed-feature-omitted:\n", 1)[1]
        self.assertIn("45.000 tests/Feature/V2/GroupImportUserTest.php", omitted)

        weights = document["mysql"]
        self.assertLessEqual(sum(weights[file] for file in selected), 120.0)

    def test_profile_entries_must_describe_discovered_tests(self) -> None:
        profile_path = ".github/feature-test-timings.json"
        document = json.loads((self.root / profile_path).read_text())
        document["mysql"]["tests/Feature/ExplicitlyExcludedTest.php"] = 5
        self.write_json(profile_path, document)

        result = self.run_php(
            "scripts/ci/verify-feature-shards.php",
            check=False,
        )

        self.assertNotEqual(0, result.returncode)
        self.assertIn(
            "contains tests outside the discovered feature inventory",
            result.stderr,
        )

    def test_shard_budget_warns_over_fifteen_minutes_and_fails_at_the_timeout(self) -> None:
        profile_path = ".github/feature-test-timings.json"
        document = json.loads((self.root / profile_path).read_text())

        document["mysql"][self.known_features[0]] = 1000.0
        self.write_json(profile_path, document)
        warned = self.run_php("scripts/ci/verify-feature-shards.php")
        self.assertIn("::warning title=Feature shard budget::Feature shard mysql/", warned.stdout)
        self.assertIn("predicted at 1000 s", warned.stdout)

        document["mysql"][self.known_features[0]] = 1200.0
        self.write_json(profile_path, document)
        refused = self.run_php("scripts/ci/verify-feature-shards.php", check=False)
        self.assertNotEqual(0, refused.returncode)
        self.assertIn("at or over the 1200 s shard timeout", refused.stderr)

    def test_malformed_profile_fails_validation(self) -> None:
        profile_path = ".github/feature-test-timings.json"
        document = json.loads((self.root / profile_path).read_text())
        document["mysql"][self.known_features[0]] = -1
        self.write_json(profile_path, document)

        result = self.run_php(
            "scripts/ci/verify-feature-shards.php",
            check=False,
        )

        self.assertNotEqual(0, result.returncode)
        self.assertIn("must be greater than zero", result.stderr)

    def test_duplicate_or_unassigned_features_fail_validation(
        self,
    ) -> None:
        cases = {
            "duplicate": (
                [
                    self.known_features[0],
                    self.known_features[0],
                    self.known_features[1],
                    self.known_features[2],
                    *self.filler_features,
                ],
                f"Duplicated: [{self.known_features[0]}]",
            ),
            "unassigned": (
                self.known_features + self.filler_features,
                f"Missing: [{self.unseen_feature}]",
            ),
        }

        for name, (assignments, expected_error) in cases.items():
            with self.subTest(name=name):
                assignment_literal = ",\n    ".join(
                    f"'{assignment}'" for assignment in assignments
                )
                self.write(
                    "scripts/ci/split-feature-tests.php",
                    "<?php\n"
                    "$options = getopt('', [\n"
                    "    'dir:',\n"
                    "    'shard:',\n"
                    "    'shards:',\n"
                    "    'weights:',\n"
                    "    'weight-profile:',\n"
                    "]);\n"
                    "$assignments = [\n"
                    f"    {assignment_literal},\n"
                    "];\n"
                    "echo $assignments[(int) $options['shard']] . PHP_EOL;\n",
                )

                result = self.run_php(
                    "scripts/ci/verify-feature-shards.php",
                    check=False,
                )

                self.assertNotEqual(0, result.returncode)
                self.assertIn(expected_error, result.stderr)


class BuildWorkflowTrustTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls) -> None:
        cls.build = BUILD_WORKFLOW.read_text()
        cls.release_verification = RELEASE_VERIFICATION_WORKFLOW.read_text()
        cls.unit_coverage_launcher = (ROOT / "scripts/ci/coverage-unit-php.sh").read_text()
        cls.mysql_coverage_launcher = (ROOT / "scripts/ci/coverage-mysql-php.sh").read_text()
        cls.workflow_sources = [
            path.read_text() for path in (ROOT / ".github/workflows").glob("*.yml")
        ]

    def test_build_has_no_release_credentials_and_does_not_persist_checkout_token(
        self,
    ) -> None:
        self.assertIn("\npermissions:\n  contents: read\n", self.build)
        analysis = self.job_source("sonar-coverage")
        self.assertNotIn("${{ secrets.", self.build.replace(analysis, "", 1))
        self.assertEqual(
            ["SONAR_TOKEN"],
            re.findall(r"\$\{\{\s*secrets\.([A-Z0-9_]+)\s*\}\}", analysis),
        )
        self.assertIn(
            "if: github.event_name != 'pull_request' && github.ref == 'refs/heads/main'",
            analysis,
        )
        all_workflows = "\n".join(self.workflow_sources)
        checkout_count = all_workflows.count("uses: actions/checkout@")
        self.assertGreater(checkout_count, 0)
        self.assertEqual(
            checkout_count,
            all_workflows.count("persist-credentials: false"),
        )

    def test_pull_request_caches_are_separate_from_protected_run_caches(self) -> None:
        cache_count = self.build.count("uses: actions/cache@")
        self.assertGreater(cache_count, 0)
        self.assertEqual(
            cache_count,
            self.build.count("key: ${{ github.event_name }}-${{ runner.os }}-php-"),
        )
        self.assertEqual(
            cache_count,
            self.build.count("${{ github.event_name }}-${{ runner.os }}-php-") // 2,
        )

    def test_release_verification_cannot_be_triggered_by_pull_requests(self) -> None:
        trigger = self.release_verification.split("\npermissions:", 1)[0]
        self.assertNotIn("pull_request", trigger)

    def test_published_laravel_upgrade_depends_on_package_verification(self) -> None:
        published_ancestors = workflow_job_ancestors(
            self.release_verification,
            "laravel-upgrade",
        )

        self.assertEqual({"published-package"}, published_ancestors)
        self.assertEqual(
            {"published-package"},
            workflow_job_ancestors(self.release_verification, "compensation-upgrade"),
        )
        self.assertEqual(
            {"published-package"},
            workflow_job_ancestors(self.release_verification, "state-machine-upgrade"),
        )

    def test_target_branch_jobs_skip_pull_requests(self) -> None:
        for job in (
            "feature-mysql",
            "feature-mariadb",
            "coverage-unit",
            "coverage",
        ):
            source = self.job_source(job)
            self.assertIn("github.event_name != 'pull_request'", source)

    def test_unit_and_mysql_coverage_collect_without_waiting_for_each_other(self) -> None:
        for producer in ("coverage-unit", "feature-mysql"):
            with self.subTest(producer=producer):
                self.assertEqual({"preflight"}, workflow_job_ancestors(self.build, producer))

        unit = self.job_source("coverage-unit")
        self.assertIn("run: bash scripts/ci/coverage-unit-php.sh run", unit)
        self.assertIn("--coverage-clover=coverage.xml --testsuite unit", self.unit_coverage_launcher)
        self.assertIn("if-no-files-found: error", unit)

    def test_partial_coverage_does_not_add_unexecuted_file_line_maps(self) -> None:
        # The complete unit report owns the source inventory. A shard must not
        # merge static fallback lines into another report's PCOV line map.
        full = ET.parse(ROOT / "phpunit.xml").getroot()
        partial = ET.parse(ROOT / "phpunit.feature-coverage.xml").getroot()
        self.assertEqual("true", full.find("coverage").get("includeUncoveredFiles"))
        self.assertEqual("false", partial.find("coverage").get("includeUncoveredFiles"))
        partial.find("coverage").set("includeUncoveredFiles", "true")
        self.assertEqual(ET.tostring(full), ET.tostring(partial))
        mysql = self.job_source("feature-mysql")
        self.assertIn("run: bash scripts/ci/coverage-mysql-php.sh run", mysql)
        self.assertIn("--configuration phpunit.feature-coverage.xml", self.mysql_coverage_launcher)
        self.assertNotIn("--configuration", self.job_source("coverage-unit"))
        self.assertNotIn("--configuration", self.unit_coverage_launcher)
        self.assertIn("--contract=resources/v2-unit-coverage-contract.json", self.unit_coverage_launcher)

    def test_release_candidate_requires_installed_embedded_replay(self) -> None:
        preflight = self.job_source("preflight")
        self.assertIn("REPLAY_DISPATCH: ${{ inputs.embedded_release_replay }}", preflight)
        self.assertIn("github.event.pull_request.base.sha", preflight)
        self.assertIn("github.event.before", preflight)
        self.assertIn('git rev-parse --verify "refs/tags/$baseline^{commit}"', preflight)
        replay = self.job_source("embedded-release-replay")
        self.assertIn("if: needs.preflight.outputs.replay_required == 'true'", replay)
        self.assertIn('git archive --format=zip --prefix=workflow/ HEAD', replay)
        self.assertIn("scripts/ci/verify-release-archive.py", replay)
        self.assertIn("repository: durable-workflow/.github", replay)
        self.assertRegex(replay, r"WORKFLOW_CORPUS_REVISION: [a-f0-9]{40}\n")
        self.assertIn('test "$(git -C .embedded-release-corpus rev-parse HEAD)" = "$WORKFLOW_CORPUS_REVISION"', replay)
        self.assertIn('test -f "$retained/manifest.json"', replay)
        self.assertIn("run: bash scripts/ci/upgrade-php.sh prepare 8.3 laravel", replay)
        self.assertIn("run: bash scripts/ci/release-replay-php.sh", replay)
        self.assertIn("embedded-release-replay", workflow_job_needs(self.build, "build"))
        build = self.job_source("build")
        self.assertIn("REPLAY_RESULT: ${{ needs.embedded-release-replay.result }}", build)
        self.assertIn("true:success|false:skipped", build)

    def test_pull_request_tracing_is_independent_and_required(self) -> None:
        self.assertEqual({"preflight"}, workflow_job_ancestors(self.build, "pr-tracing"))
        self.assertNotIn("pr-tracing", workflow_job_ancestors(self.build, "pr-unit-contracts"))
        self.assertIn("github.event_name == 'pull_request'", self.job_source("pr-tracing"))
        self.assertIn("pr-tracing", workflow_job_needs(self.build, "build"))

        gate = self.job_source("build")
        for result in ("failure", "cancelled", "skipped"):
            with self.subTest(result=result):
                command = 'test "${{ needs.pr-tracing.result }}" = "success"'
                self.assertIn(command, gate)
                refused = subprocess.run(
                    ["sh", "-c", command.replace("${{ needs.pr-tracing.result }}", result)],
                    check=False,
                    capture_output=True,
                )
                self.assertNotEqual(0, refused.returncode)

        self.assertIn('test "${{ needs.pr-tracing.result }}" = "skipped"', gate)

    def test_pull_requests_run_the_same_unit_suite_as_coverage_unit(self) -> None:
        self.assertEqual({"preflight"}, workflow_job_ancestors(self.build, "pr-unit"))
        source = self.job_source("pr-unit")
        self.assertIn("github.event_name == 'pull_request'", source)
        self.assertIn("vendor/bin/phpunit --testsuite unit", source)
        self.assertIn("image: redis", source)
        self.assertIn("pr-unit", workflow_job_needs(self.build, "build"))
        self.assertIn("shard: [0, 1]", source)
        self.assertIn("--shard=${{ matrix.shard }} --shards=2", source)
        self.assertIn("xargs -a /tmp/pr-unit-files vendor/bin/phpunit --testsuite unit", source)

        unit_files = sorted(str(path.relative_to(ROOT)) for path in (ROOT / "tests/Unit").rglob("*Test.php"))
        assigned_files = []
        for shard in range(2):
            assigned = subprocess.check_output(
                [
                    "php",
                    "scripts/ci/split-feature-tests.php",
                    "--dir=tests/Unit",
                    f"--shard={shard}",
                    "--shards=2",
                ],
                cwd=ROOT,
                text=True,
            ).splitlines()
            self.assertTrue(assigned)
            assigned_files.extend(assigned)
        self.assertEqual(unit_files, sorted(assigned_files))

        gate = self.job_source("build")
        self.assertIn('test "${{ needs.pr-unit.result }}" = "success"', gate)
        self.assertIn('test "${{ needs.pr-unit.result }}" = "skipped"', gate)

    def test_pull_requests_run_the_postgresql_feature_suite(self) -> None:
        source = self.job_source("feature-postgresql")
        self.assertNotIn("    if: ${{ github.event_name != 'pull_request' }}\n", source)
        self.assertIn("feature-postgresql", workflow_job_needs(self.build, "build"))
        gate = self.job_source("build")
        self.assertIn('test "${{ needs.feature-postgresql.result }}" = "success"', gate)
        self.assertNotIn('test "${{ needs.feature-postgresql.result }}" = "skipped"', gate)

    def test_combined_coverage_waits_for_both_producers_and_requires_every_report(self) -> None:
        self.assertEqual(
            {"preflight", "feature-mysql", "coverage-unit"},
            set(workflow_job_needs(self.build, "coverage")),
        )
        aggregate = self.job_source("coverage")
        sonar_upload = aggregate.split("    - name: Send Clover reports", 1)[1].split("    - name:", 1)[0]
        codecov_upload = aggregate.split("    - name: Upload coverage to Codecov", 1)[1].split("    - name:", 1)[0]
        self.assertIn("artifact-ids: ${{ needs.coverage-unit.outputs.unit_artifact_id }}", aggregate)
        self.assertIn("digest-mismatch: error", aggregate)
        for report in ["coverage.xml"] + [
            f"build/feature-coverage/mysql-shard-{shard}-coverage.xml" for shard in range(12)
        ]:
            with self.subTest(report=report):
                self.assertIn(f"--clover={report}", aggregate)
                self.assertIn(report, sonar_upload)
                self.assertIn(report, codecov_upload)

    def test_required_check_has_explicit_pull_request_and_target_contracts(self) -> None:
        build_job = self.job_source("build")
        self.assertIn("Check pull-request gate", build_job)
        self.assertIn("Check target-branch matrix", build_job)
        self.assertIn("needs.regression-corpus.result", build_job)
        self.assertIn('test "${{ needs.coverage-unit.result }}" = "skipped"', build_job)
        self.assertIn('test "${{ needs.coverage-unit.result }}" = "success"', build_job)

    def job_source(self, name: str) -> str:
        return workflow_job_source(self.build, name)


class PublishedPackageAdmissionTest(unittest.TestCase):
    def step_script(self, identity: str) -> str:
        source = workflow_job_source(RELEASE_VERIFICATION_WORKFLOW.read_text(), "published-package")
        for step in source.split("      - "):
            if re.search(rf"(?m)^        id: {re.escape(identity)}$", step):
                return textwrap.dedent(step.split("        run: |\n", 1)[1]).rstrip()
        self.fail(f"Missing executable release step {identity}")

    def test_release_checks_use_the_owned_scratch_after_runner_context_is_applied(self) -> None:
        source = workflow_job_source(RELEASE_VERIFICATION_WORKFLOW.read_text(), "published-package")
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            scripts = root / "scripts/ci"
            scripts.mkdir(parents=True)
            owned = root / "owned"
            owned.mkdir()
            for name in ("check-packagist-release.sh", "check-platform-conformance-mirror.sh"):
                with self.subTest(script=name):
                    script = scripts / name
                    script.write_text('#!/bin/sh\nprintf "%s\\n" "$RUNNER_TEMP"\n')
                    script.chmod(0o755)
                    line = next(
                        line.split("run: ", 1)[1]
                        for line in source.splitlines()
                        if "run: " in line and line.endswith("scripts/ci/" + name)
                    )
                    result = subprocess.run(
                        ["bash", "-c", line], cwd=root,
                        env={"PATH": os.defpath, "RUNNER_TEMP": str(root), "TMPDIR": str(owned)},
                        capture_output=True, text=True, check=True, timeout=5,
                    )
                    self.assertEqual(str(owned), result.stdout.strip())

    def environment(self, output: Path) -> dict[str, str]:
        return {
            "PATH": os.defpath,
            "GITHUB_REPOSITORY": "durable-workflow/workflow",
            "GITHUB_RUN_ATTEMPT": "1",
            "GITHUB_WORKFLOW_SHA": "a" * 40,
            "GITHUB_SHA": "b" * 40,
            "GITHUB_EVENT_NAME": "workflow_dispatch",
            "GITHUB_REF": "refs/heads/main",
            "GITHUB_REF_TYPE": "branch",
            "GITHUB_REF_NAME": "main",
            "INPUT_TAG": "2.20.4",
            "RELEASE_TAG": "2.20.4",
            "GITHUB_OUTPUT": str(output),
        }

    def test_release_admission_accepts_only_the_bound_stable_context(self) -> None:
        with tempfile.TemporaryDirectory() as directory:
            output = Path(directory) / "outputs"
            accepted = [
                {},
                {"GITHUB_EVENT_NAME": "push", "GITHUB_REF_TYPE": "tag",
                 "GITHUB_REF": "refs/tags/2.20.4", "GITHUB_REF_NAME": "2.20.4"},
            ]
            refused = [
                {"GITHUB_REPOSITORY": "other/workflow"},
                {"GITHUB_RUN_ATTEMPT": "2"},
                {"GITHUB_WORKFLOW_SHA": "main"},
                {"GITHUB_EVENT_NAME": "pull_request"},
                {"GITHUB_REF": "refs/tags/2.20.4"},
                {"INPUT_TAG": "v2.20.4"},
                {"INPUT_TAG": "2.20.4-rc1"},
                {"INPUT_TAG": "2.020.4"},
                {"INPUT_TAG": "../../main"},
                {"GITHUB_EVENT_NAME": "push", "GITHUB_REF_TYPE": "tag",
                 "GITHUB_REF": "refs/tags/2.20.3", "GITHUB_REF_NAME": "2.20.4"},
            ]
            for changes, expected in [(case, True) for case in accepted] + [(case, False) for case in refused]:
                with self.subTest(changes=changes):
                    output.unlink(missing_ok=True)
                    result = subprocess.run(
                        ["bash", "-c", self.step_script("release")],
                        env=self.environment(output) | changes, capture_output=True, text=True, timeout=5,
                    )
                    self.assertEqual(expected, result.returncode == 0, result.stderr)
                    if expected:
                        self.assertEqual("tag=2.20.4\n", output.read_text())
                    else:
                        self.assertFalse(output.exists())

    def test_product_binding_peels_the_tag_without_replacing_the_harness(self) -> None:
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            output = root / "outputs"
            def git(*arguments: str) -> str:
                return subprocess.check_output(
                    ["git", "-c", "user.name=Fixture", "-c", "user.email=fixture@example.invalid", *arguments],
                    cwd=root, text=True, stderr=subprocess.DEVNULL, timeout=5,
                ).strip()
            git("init", "-q")
            git("commit", "--allow-empty", "-qm", "Product")
            product = git("rev-parse", "HEAD")
            git("tag", "-am", "Product tag", "2.20.4")
            git("commit", "--allow-empty", "-qm", "Maintained harness")
            harness = git("rev-parse", "HEAD")
            environment = self.environment(output) | {"GITHUB_WORKFLOW_SHA": harness}
            result = subprocess.run(
                ["bash", "-c", self.step_script("product")], cwd=root,
                env=environment, capture_output=True, text=True, timeout=5,
            )
            self.assertEqual(0, result.returncode, result.stderr)
            self.assertEqual(f"revision={product}\n", output.read_text())
            self.assertEqual(harness, git("rev-parse", "HEAD"))
            output.unlink()
            result = subprocess.run(
                ["bash", "-c", self.step_script("product")], cwd=root,
                env=environment | {"GITHUB_EVENT_NAME": "push", "GITHUB_SHA": harness},
                capture_output=True, text=True, timeout=5,
            )
            self.assertNotEqual(0, result.returncode)
            self.assertFalse(output.exists())

    def test_product_metadata_must_match_the_selected_tag(self) -> None:
        script = self.step_script("product_metadata")
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            product = root / ".release-product"
            product.mkdir()
            manifest = product / "composer.json"
            for train, expected in [("2.20.4", True), ("2.21.0", False)]:
                with self.subTest(train=train):
                    manifest.write_text(json.dumps({"name": "durable-workflow/workflow", "extra": {
                        "durable-workflow": {"product-train": train},
                    }}))
                    result = subprocess.run(
                        ["bash", "-c", script], cwd=root,
                        env=self.environment(root / "outputs"), capture_output=True, text=True, timeout=5,
                    )
                    self.assertEqual(expected, result.returncode == 0, result.stderr)

    def test_matrix_failure_does_not_publish_an_empty_successful_output(self) -> None:
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            output = root / "outputs"
            php = root / "php"
            environment = self.environment(output) | {"PATH": str(root) + os.pathsep + os.defpath}
            php.write_text("#!/bin/sh\nexit 23\n")
            php.chmod(0o700)
            result = subprocess.run(
                ["bash", "-e", "-c", self.step_script("laravel-matrix")],
                env=environment, capture_output=True, text=True, timeout=5,
            )
            self.assertEqual(23, result.returncode)
            self.assertFalse(output.exists())
            php.write_text("#!/bin/sh\nprintf '%s\\n' '{\"include\":[]}'\n")
            result = subprocess.run(
                ["bash", "-e", "-c", self.step_script("laravel-matrix")],
                env=environment, capture_output=True, text=True, timeout=5,
            )
            self.assertEqual(0, result.returncode, result.stderr)
            self.assertEqual('matrix={"include":[]}\n', output.read_text())


class SystemPythonBootstrapSelectionTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        source = RELEASE_VERIFICATION_WORKFLOW.read_text()
        step = source.split("      - name: Select the trusted system Python\n", 1)[1]
        cls.script = textwrap.dedent(step.split("<<'PYTHON'\n", 1)[1].split("          PYTHON\n", 1)[0])

    def selection(self, *, version=(3, 12, 3), location="", foreign_alias=False):
        with tempfile.TemporaryDirectory() as directory:
            output = Path(directory) / "github-path"
            output.touch(mode=0o600)
            def canonical(path, strict=False):
                if foreign_alias and str(path) == "/usr/bin/python":
                    return Path("/opt/shared/python")
                return Path("/usr/bin/python3.12")
            with patch.dict(os.environ, {"GITHUB_PATH": str(output), "pythonLocation": location}, clear=True), \
                    patch.object(sys, "version_info", version), \
                    patch.object(sys, "executable", "/usr/bin/python3"), \
                    patch.object(Path, "resolve", autospec=True, side_effect=canonical):
                try:
                    exec(compile(self.script, "actual-system-python-step", "exec"), {})
                except ValueError as error:
                    return output.read_text(), str(error)
            return output.read_text(), None

    def test_exact_system_alias_is_selected_before_bootstrap(self):
        output, error = self.selection()
        self.assertEqual("/usr/bin\n", output)
        self.assertIsNone(error)

    def test_toolcache_selection_refuses_before_path_change(self):
        output, error = self.selection(location="/opt/hostedtoolcache/Python/3.12.16/x64")
        self.assertEqual("", output)
        self.assertIn("without toolcache", error)

    def test_changed_system_alias_refuses_before_path_change(self):
        output, error = self.selection(foreign_alias=True)
        self.assertEqual("", output)
        self.assertIn("exact reviewed origin", error)

    def test_other_python_version_refuses_before_path_change(self):
        output, error = self.selection(version=(3, 13, 0))
        self.assertEqual("", output)
        self.assertIn("Ubuntu 24 system Python", error)


if __name__ == "__main__":
    unittest.main()
