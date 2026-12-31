import { execFileSync, spawnSync } from "node:child_process"
import { existsSync, readdirSync, readFileSync } from "node:fs"
import { dirname, resolve } from "node:path"
import { fileURLToPath } from "node:url"

const root = dirname(dirname(fileURLToPath(import.meta.url)))
const manifestPath = resolve(root, "test-manifest.json")
const args = new Set(process.argv.slice(2))
const manifest = JSON.parse(readFileSync(manifestPath, "utf8"))
const environments = new Set(["standalone-php", "wordpress-runtime", "node", "browser-wp-codebox", "operator-only"])

if (process.argv[1] === fileURLToPath(import.meta.url)) {
  try {
    run()
  } catch (error) {
    console.error(error.message)
    process.exitCode = 1
  }
}

function run() {
  validateManifest()
  validateRuntimeRegexBudget()
  if (args.has("--check")) return

  const selectedEnvironments = args.has("--all")
    ? environments
    : args.has("--wordpress-runtime")
    ? new Set(["wordpress-runtime"])
    : new Set(["standalone-php", "node"])
  const selected = expandManifestTests(manifest.tests).filter((test) => selectedEnvironments.has(test.environment))
  if (selected.some((test) => test.environment === "standalone-php")) {
    execFileSync("bash", [resolve(root, "tools/prepare-wordpress-core-fixture.sh")], { cwd: root, stdio: "inherit", env: process.env })
    process.env.STATIC_SITE_IMPORTER_WP_ROOT ||= resolve(root, "vendor/wordpress-core")
  }
  const results = { passed: [], failed: [], skipped: [] }

  for (const test of selected) {
    if (test.environment === "operator-only") {
      results.skipped.push(`${test.path} (operator-only acceptance: ${commandFor(test).join(" ")})`)
      continue
    }
    if (test.command?.[0] === "phpunit") {
      results.skipped.push(`${test.path} (runs in Homeboy Test)`)
      continue
    }
    if (test.known_failure) {
      results.skipped.push(`${test.path} (known failure: ${test.known_failure})`)
      continue
    }
    if (test.environment === "browser-wp-codebox" && !process.env.STATIC_SITE_IMPORTER_THEME_DIR) {
      results.skipped.push(`${test.path} (set STATIC_SITE_IMPORTER_THEME_DIR after a WP Codebox or WordPress import)`)
      continue
    }

    const command = commandFor(test)
    const result = spawnSync(command[0], command.slice(1), { cwd: root, stdio: "inherit", env: process.env })
    if (result.status === 0) results.passed.push(test.path)
    else results.failed.push(test.path)
  }

  for (const environment of environments) {
    const count = expandManifestTests(manifest.tests).filter((test) => test.environment === environment).length
    const selectedCount = selected.filter((test) => test.environment === environment).length
    console.log(`${environment}: ${selectedCount ? `selected ${selectedCount}` : `skipped ${count}`}`)
  }
  for (const failed of results.failed) console.log(`FAILED ${failed}`)
  console.log(`passed: ${results.passed.length}; failed: ${results.failed.length}; intentionally skipped: ${results.skipped.length}`)
  for (const skipped of results.skipped) console.log(`SKIP ${skipped}`)
  if (results.failed.length) process.exitCode = 1
}

export function validateRuntimeRegexBudget(directory = resolve(root, "includes")) {
  const limit = 22
  const count = readdirSync(directory, { withFileTypes: true })
    .filter((entry) => entry.isFile() && /runtime.*\.php$/.test(entry.name))
    .reduce((total, entry) => total + [...readFileSync(resolve(directory, entry.name), "utf8")
      .matchAll(/\bpreg_replace\w*\s*\(/gi)].length, 0)
  if (count > limit) fail(`runtime preg_replace* call count rose to ${count} (limit ${limit})`)
}

export function commandFor(test) {
  if (test.command) return test.command
  if (test.environment === "standalone-php") return ["php", test.path]
  if (test.environment === "node") return ["node", "--test", test.path]
  if (test.environment === "wordpress-runtime") return ["node", "tools/run-wordpress-runtime-test.mjs", test.path]
  return ["node", test.path]
}

export function validateManifest(candidate = manifest, directory = root) {
  if (candidate.schema !== "static-site-importer/test-manifest/v1") fail("unexpected manifest schema")
  const declared = new Set()
  for (const test of candidate.tests) {
    if ("command" in test && (!Array.isArray(test.command) || !test.command.length || test.command.some((argument) => typeof argument !== "string" || !argument.trim()))) {
      fail(`command for ${test.path} must be a non-empty array of non-empty strings`)
    }
    if ("known_failure" in test && !/#\d+/.test(test.known_failure)) fail(`known_failure for ${test.path} must name an issue`)
    if (!environments.has(test.environment)) fail(`unknown environment for ${test.path}: ${test.environment}`)
    if (isPattern(test.path)) {
      validatePattern(test)
      const expanded = expandPattern(test.path, directory)
      if (!expanded.length) fail(`declared test pattern matches no file: ${test.path}`)
      for (const path of expanded) {
        if (declared.has(path)) fail(`test is declared more than once: ${path}`)
        declared.add(path)
      }
      continue
    }
    if (declared.has(test.path)) fail(`test is declared more than once: ${test.path}`)
    if (!existsSync(resolve(directory, test.path))) fail(`declared test does not exist: ${test.path}`)
    declared.add(test.path)
  }

  const executable = discoverExecutableTests(directory)
  const exclusions = Object.keys(candidate.exclusions || {})
  for (const path of executable) {
    if (!declared.has(path) && !exclusions.some((pattern) => matches(pattern, path))) fail(`undeclared executable test: ${path}`)
  }

  const homeboy = JSON.parse(readFileSync(resolve(directory, "homeboy.json"), "utf8"))
  const declaredStandalone = [...(homeboy.extensions?.wordpress?.settings?.standalone_php_test_paths ?? [])].sort()
  const projected = expandManifestTests(candidate.tests, directory)
    .filter((test) => test.environment === "standalone-php")
    .map((test) => test.path)
    .sort()
  if (JSON.stringify(declaredStandalone) !== JSON.stringify(projected)) fail("homeboy.json standalone_php_test_paths is not the standalone PHP projection of test-manifest.json")
}

// A pattern entry (`lab/import-loop/tests/*.test.mjs`) stands for every file its
// single `*` matches within one directory; each match runs with the entry's environment.
export function expandManifestTests(tests, directory = root) {
  return tests.flatMap((test) => isPattern(test.path)
    ? expandPattern(test.path, directory).map((path) => ({ ...test, path }))
    : [test])
}

function isPattern(path) {
  return path.includes("*")
}

function validatePattern(test) {
  const slash = test.path.lastIndexOf("/")
  const name = test.path.slice(slash + 1)
  if (test.path.slice(0, slash + 1).includes("*") || (name.match(/\*/g) || []).length !== 1) {
    fail(`test pattern must use a single * in its file name, matched within one directory: ${test.path}`)
  }
  if ("command" in test) fail(`test pattern cannot declare an explicit command: ${test.path}`)
}

function expandPattern(pattern, directory = root) {
  const slash = pattern.lastIndexOf("/")
  const folder = pattern.slice(0, slash + 1)
  const [prefix, suffix] = pattern.slice(slash + 1).split("*")
  const absolute = resolve(directory, folder || ".")
  if (!existsSync(absolute)) return []
  return readdirSync(absolute, { withFileTypes: true })
    .filter((entry) => entry.isFile() && entry.name.length >= prefix.length + suffix.length && entry.name.startsWith(prefix) && entry.name.endsWith(suffix))
    .map((entry) => folder + entry.name)
    .sort()
}

export function discoverExecutableTests(directory = root) {
  return execFileSync("git", ["ls-files", "-z", "--cached", "--others", "--exclude-standard", "--", "tests", "tools", "lab"], { cwd: directory, encoding: "utf8" })
    .split("\0").filter(Boolean)
    // The index still lists unstaged deletions; validate the runnable working tree.
    .filter((path) => existsSync(resolve(directory, path)))
    .filter(isExecutableTest)
}

function isExecutableTest(path) {
  return (/^tests\/.*\.(?:php|cjs|mjs|js)$/).test(path) || /^(?:tools|lab)\/.*\.test\.mjs$/.test(path)
}

function matches(pattern, path) {
  return pattern.endsWith("/**") ? path.startsWith(pattern.slice(0, -2)) : path === pattern
}

function fail(message) {
  throw new Error(`Test manifest error: ${message}`)
}
