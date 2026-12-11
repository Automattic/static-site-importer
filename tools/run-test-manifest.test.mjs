import assert from "node:assert/strict"
import { execFileSync, spawnSync } from "node:child_process"
import { mkdtempSync, mkdirSync, rmSync, writeFileSync } from "node:fs"
import { tmpdir } from "node:os"
import { join } from "node:path"
import test from "node:test"
import { commandFor, discoverExecutableTests, expandManifestTests, validateManifest, validateRuntimeRegexBudget } from "./run-test-manifest.mjs"

test("discovery omits unstaged deletions but retains tracked and new tests", () => {
  const directory = mkdtempSync(join(tmpdir(), "ssi-test-manifest-"))
  try {
    execFileSync("git", ["init", "--quiet", directory])
    mkdirSync(join(directory, "tests"))
    for (const name of ["retired.php", "retained.php"]) {
      writeFileSync(join(directory, "tests", name), "<?php\n")
    }
    execFileSync("git", ["add", "tests"], { cwd: directory })
    rmSync(join(directory, "tests", "retired.php"))
    writeFileSync(join(directory, "tests", "replacement.php"), "<?php\n")
    assert.deepEqual(discoverExecutableTests(directory).sort(), [
      "tests/replacement.php", "tests/retained.php",
    ])
  } finally {
    rmSync(directory, { recursive: true, force: true })
  }
})

test("runtime regex inventory forbids growth across runtime files", () => {
  validateRuntimeRegexBudget()
  const directory = mkdtempSync(join(tmpdir(), "ssi-runtime-inventory-"))
  try {
    writeFileSync(join(directory, "one-runtime.php"), "<?php\n" + "preg_replace( '', '', '' );\n".repeat(22))
    writeFileSync(join(directory, "unrelated.php"), "<?php preg_replace( '', '', '' );")
    assert.doesNotThrow(() => validateRuntimeRegexBudget(directory))
    writeFileSync(join(directory, "two-runtime-extra.php"), "<?php \\preg_replace_callback_array\n( [], '' );")
    assert.throws(() => validateRuntimeRegexBudget(directory), /rose to 23 \(limit 22\)/)
  } finally {
    rmSync(directory, { recursive: true, force: true })
  }
})

test("explicit command arguments retain spaces", () => {
  const command = ["node", "-e", "process.stdout.write(process.argv[1])", "argument with spaces"]

  assert.deepEqual(commandFor({ command }), command)
  const result = spawnSync(command[0], command.slice(1), { encoding: "utf8" })
  assert.equal(result.status, 0)
  assert.equal(result.stdout, "argument with spaces")
})

test("implicit commands retain their environment defaults", () => {
  assert.deepEqual(commandFor({ path: "tests/example.php", environment: "standalone-php" }), ["php", "tests/example.php"])
  assert.deepEqual(commandFor({ path: "tools/example.test.mjs", environment: "node" }), ["node", "--test", "tools/example.test.mjs"])
})

test("manifest rejects invalid explicit command declarations", () => {
  for (const command of ["node script.mjs", [], ["node", ""], ["node", " "]]) {
    assert.throws(
      () => validateManifest({
        schema: "static-site-importer/test-manifest/v1",
        tests: [{ path: "tools/run-test-manifest.mjs", environment: "node", command }],
      }),
      /command for tools\/run-test-manifest\.mjs must be a non-empty array of non-empty strings/,
    )
  }
})

function patternRepository(files) {
  const directory = mkdtempSync(join(tmpdir(), "ssi-test-manifest-pattern-"))
  execFileSync("git", ["init", "--quiet", directory])
  for (const file of files) {
    mkdirSync(join(directory, file, ".."), { recursive: true })
    writeFileSync(join(directory, file), "")
  }
  writeFileSync(join(directory, "homeboy.json"), JSON.stringify({ extensions: { wordpress: { settings: { standalone_php_test_paths: [] } } } }))
  return directory
}

const pattern = { path: "lab/loop/tests/*.test.mjs", environment: "node" }
const manifestWith = (tests) => ({ schema: "static-site-importer/test-manifest/v1", tests })

test("a single-star pattern entry declares every match within one directory", () => {
  const directory = patternRepository(["lab/loop/tests/a.test.mjs", "lab/loop/tests/b.test.mjs", "lab/loop/tests/helper.mjs", "lab/loop/tests/nested/c.test.mjs"])
  try {
    assert.deepEqual(expandManifestTests([pattern], directory), [
      { path: "lab/loop/tests/a.test.mjs", environment: "node" },
      { path: "lab/loop/tests/b.test.mjs", environment: "node" },
    ])
    assert.deepEqual(expandManifestTests([pattern], directory).map(commandFor), [
      ["node", "--test", "lab/loop/tests/a.test.mjs"],
      ["node", "--test", "lab/loop/tests/b.test.mjs"],
    ])
    // The nested test is outside the pattern's directory, so discovery reports it.
    assert.throws(() => validateManifest(manifestWith([pattern]), directory), /undeclared executable test: lab\/loop\/tests\/nested\/c\.test\.mjs/)
    rmSync(join(directory, "lab/loop/tests/nested"), { recursive: true })
    assert.doesNotThrow(() => validateManifest(manifestWith([pattern]), directory))
    assert.throws(() => validateManifest(manifestWith([pattern, { path: "lab/loop/tests/a.test.mjs", environment: "node" }]), directory), /declared more than once: lab\/loop\/tests\/a\.test\.mjs/)
  } finally {
    rmSync(directory, { recursive: true, force: true })
  }
})

test("a pattern entry that matches no file fails validation", () => {
  const directory = patternRepository(["lab/loop/tests/helper.mjs"])
  try {
    assert.throws(() => validateManifest(manifestWith([pattern]), directory), /declared test pattern matches no file: lab\/loop\/tests\/\*\.test\.mjs/)
  } finally {
    rmSync(directory, { recursive: true, force: true })
  }
})

test("pattern entries allow only a single star in the file name and no explicit command", () => {
  const directory = patternRepository(["lab/loop/tests/a.test.mjs"])
  try {
    for (const path of ["lab/**/*.test.mjs", "lab/*/tests/a.test.mjs", "lab/loop/tests/*.*.mjs"]) {
      assert.throws(() => validateManifest(manifestWith([{ path, environment: "node" }]), directory), /single \* in its file name/)
    }
    assert.throws(() => validateManifest(manifestWith([{ ...pattern, command: ["node", "x.mjs"] }]), directory), /cannot declare an explicit command/)
  } finally {
    rmSync(directory, { recursive: true, force: true })
  }
})
