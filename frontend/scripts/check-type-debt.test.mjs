import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { copyFileSync, mkdirSync, mkdtempSync, rmSync, symlinkSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import path from 'node:path';
import process from 'node:process';
import { fileURLToPath } from 'node:url';
import test from 'node:test';

const frontendRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const checkerSource = path.join(frontendRoot, 'scripts', 'check-type-debt.mjs');
const typeScriptCli = path.join(frontendRoot, 'node_modules', 'typescript', 'bin', 'tsc');
const maxOutputBytes = 64 * 1024;
const timeoutMs = 30_000;

const scenarios = [
    {
        name: 'healthy source passes both commands',
        source: 'const answer: number = 42;\n',
        typecheckPasses: true,
        checkerPasses: true,
    },
    {
        name: 'type mismatch fails both commands with an actionable checker diagnostic',
        source: "const answer: number = 'wrong';\n",
        typecheckPasses: false,
        checkerPasses: false,
        checkerDiagnostic: /TS2322/,
        checkerFilename: /src[\\/]fixture\.ts/,
    },
    {
        name: 'syntax error fails both commands',
        source: 'const answer: = 42;\n',
        typecheckPasses: false,
        checkerPasses: false,
    },
    {
        name: 'missing module fails both commands',
        source: "import value from 'module-that-does-not-exist';\nvoid value;\n",
        typecheckPasses: false,
        checkerPasses: false,
    },
    {
        name: 'invalid compiler option fails both commands',
        source: 'const answer: number = 42;\n',
        configOptions: { definitelyNotACompilerOption: true },
        typecheckPasses: false,
        checkerPasses: false,
        checkerDiagnostic: /definitelyNotACompilerOption/,
    },
    {
        name: 'strict false passes tsc but fails the strictness gate',
        source: 'const answer: number = 42;\n',
        configOptions: { strict: false },
        typecheckPasses: true,
        checkerPasses: false,
        checkerDiagnostic: /Disabled strict options:.*strict/,
    },
    {
        name: 'explicit any passes tsc but fails the any gate',
        source: 'const answer: any = 42;\n',
        typecheckPasses: true,
        checkerPasses: false,
        checkerDiagnostic: /Explicit any annotations are not allowed/,
    },
    {
        name: 'suppressed mismatch passes tsc but fails the suppression gate',
        source: "// @ts-expect-error\nconst answer: number = 'wrong';\n",
        typecheckPasses: true,
        checkerPasses: false,
        checkerDiagnostic: /TypeScript suppression comments are not allowed/,
    },
];

function runNodeCommand(args, cwd) {
    const result = spawnSync(process.execPath, args, {
        cwd,
        encoding: 'utf8',
        maxBuffer: maxOutputBytes,
        timeout: timeoutMs,
    });
    if (result.error) throw result.error;
    assert.equal(typeof result.status, 'number', 'command must finish with an exit status');

    const outputBytes =
        Buffer.byteLength(result.stdout || '') + Buffer.byteLength(result.stderr || '');
    assert.ok(outputBytes <= maxOutputBytes, `Command output exceeded ${maxOutputBytes} bytes`);
    return {
        status: result.status,
        stdout: result.stdout || '',
        stderr: result.stderr || '',
    };
}

function runScenario(scenario) {
    const scratchRoot = mkdtempSync(path.join(tmpdir(), 'iarf-type-quality-'));
    const projectRoot = path.join(scratchRoot, 'project');
    const scriptsRoot = path.join(projectRoot, 'scripts');
    const sourceRoot = path.join(projectRoot, 'src');
    const configPath = path.join(projectRoot, 'tsconfig.json');

    try {
        mkdirSync(scriptsRoot, { recursive: true });
        mkdirSync(sourceRoot, { recursive: true });
        copyFileSync(checkerSource, path.join(scriptsRoot, 'check-type-debt.mjs'));
        symlinkSync(
            path.join(frontendRoot, 'node_modules'),
            path.join(projectRoot, 'node_modules'),
            process.platform === 'win32' ? 'junction' : 'dir',
        );
        writeFileSync(path.join(sourceRoot, 'fixture.ts'), scenario.source);
        writeFileSync(
            configPath,
            `${JSON.stringify(
                {
                    compilerOptions: {
                        target: 'ESNext',
                        module: 'ESNext',
                        moduleResolution: 'Bundler',
                        strict: true,
                        noEmit: true,
                        types: [],
                        ...scenario.configOptions,
                    },
                    files: ['src/fixture.ts'],
                },
                null,
                2,
            )}\n`,
        );

        const typecheck = runNodeCommand(
            [typeScriptCli, '--noEmit', '--project', configPath],
            projectRoot,
        );
        const checker = runNodeCommand(
            [path.join(scriptsRoot, 'check-type-debt.mjs')],
            projectRoot,
        );
        return { typecheck, checker };
    } finally {
        rmSync(scratchRoot, { recursive: true, force: true });
    }
}

for (const scenario of scenarios) {
    test(scenario.name, () => {
        const { typecheck, checker } = runScenario(scenario);
        assert.equal(
            typecheck.status === 0,
            scenario.typecheckPasses,
            'unexpected tsc exit status',
        );
        assert.equal(
            checker.status === 0,
            scenario.checkerPasses,
            'unexpected type-debt exit status',
        );

        if (scenario.checkerDiagnostic) {
            assert.match(checker.stdout + checker.stderr, scenario.checkerDiagnostic);
        }
        if (scenario.checkerFilename) {
            assert.match(checker.stderr, scenario.checkerFilename);
        }
    });
}
