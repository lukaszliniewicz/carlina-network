import bestzip from 'bestzip';
import {
    assertNoSymlinksInPackageInput,
    collectCompiledLanguageFiles,
    isFirstPartyTestArtifact,
    isUnshippedCalendarSource,
} from './scripts/check-artifact.mjs';
import { NOTICES_FILE, writeThirdPartyNotices } from './scripts/third-party-notices.mjs';
import fs from 'fs';
import os from 'os';
import path from 'path';
import { fileURLToPath } from 'url';

const __filename = fileURLToPath(import.meta.url);
const __dirname = path.dirname(__filename);

console.log('Syncing frontend build to plugin directory...');

const sourceDist = path.join(__dirname, 'dist');
const targetPluginDir = path.resolve(__dirname, '../wp-content/plugins/iarf-network');
const targetFrontendDir = path.join(targetPluginDir, 'frontend');
const targetDist = path.join(targetFrontendDir, 'dist');
const reuseVerifiedPluginDist = process.env.IARF_REUSE_PLUGIN_DIST === '1';

// Ensure target directory exists
if (!fs.existsSync(targetFrontendDir)) {
    fs.mkdirSync(targetFrontendDir, { recursive: true });
}

if (reuseVerifiedPluginDist) {
    console.log('Reusing the previously verified plugin frontend distribution...');
    for (const requiredAsset of ['index.html', 'sw.js', '.vite/manifest.json']) {
        if (!fs.existsSync(path.join(targetDist, requiredAsset))) {
            throw new Error(`Verified plugin distribution is missing ${requiredAsset}`);
        }
    }
} else {
    // Clean target directory to remove old hashes.
    if (fs.existsSync(targetDist)) {
        fs.rmSync(targetDist, { recursive: true, force: true });
    }
    fs.mkdirSync(targetDist, { recursive: true });

    // Copy the newly built distribution.
    fs.cpSync(sourceDist, targetDist, { recursive: true });
}

// Bump Version in PHP file unless packaging an already-versioned release.
const phpFile = path.join(targetPluginDir, 'iarf-network.php');
if (process.env.IARF_SKIP_VERSION_BUMP !== '1' && fs.existsSync(phpFile)) {
    let phpContent = fs.readFileSync(phpFile, 'utf8');
    // Bump Header Version
    const versionRegex = /Version:\s*(\d+\.\d+\.\d+)/;
    const match = phpContent.match(versionRegex);

    if (match) {
        const oldVer = match[1];
        const parts = oldVer.split('.').map(Number);
        parts[2]++; // Increment patch
        const newVer = parts.join('.');
        console.log(`Bumping plugin version: ${oldVer} -> ${newVer}`);

        // Update header
        phpContent = phpContent.replace(versionRegex, `Version: ${newVer}`);

        // The constant other plugins read carries the same version.
        phpContent = phpContent.replace(
            `define( 'IARF_NETWORK_VERSION', '${oldVer}' );`,
            `define( 'IARF_NETWORK_VERSION', '${newVer}' );`,
        );

        fs.writeFileSync(phpFile, phpContent);
    }
}

console.log('Creating plugin zip...');

// The archive holds one folder. WordPress installs an upload under the name of its single
// top folder; a flat archive gets a new random folder name, and a second copy, every time.
const packageFolder = 'iarf-network';
const packageSources = [
    'iarf-network.php',
    'uninstall.php',
    'inc',
    'config',
    'assets',
    'frontend/dist',
    'vendor',
];
packageSources.push(...collectCompiledLanguageFiles(targetPluginDir));
const packageStagingDir = fs.mkdtempSync(path.join(os.tmpdir(), 'iarf-network-package-'));
const stagedFolder = path.join(packageStagingDir, packageFolder);
const stagedArchive = path.join(packageStagingDir, 'iarf-network.zip');
const destinationArchive = path.resolve(__dirname, '../iarf-network.zip');

try {
    for (const source of packageSources) {
        const sourcePath = path.join(targetPluginDir, source);
        const destinationPath = path.join(stagedFolder, source);
        fs.mkdirSync(path.dirname(destinationPath), { recursive: true });
        fs.cpSync(sourcePath, destinationPath, {
            recursive: true,
            filter: (candidate) =>
                path.basename(candidate) !== 'node_modules' &&
                !isFirstPartyTestArtifact(path.relative(targetPluginDir, candidate)) &&
                !isUnshippedCalendarSource(path.relative(targetPluginDir, candidate)),
        });
        assertNoSymlinksInPackageInput(destinationPath, 'Network package staging input');
    }
    // The licence stands once in the repository, at its root, and travels with the plugin.
    fs.copyFileSync(path.resolve(__dirname, '../LICENSE'), path.join(stagedFolder, 'LICENSE'));
    // Written from what the package carries, so a module or package without a notice stops here.
    writeThirdPartyNotices({
        frontendRoot: __dirname,
        pluginRoot: targetPluginDir,
        outFile: path.join(stagedFolder, NOTICES_FILE),
    });

    await bestzip({
        source: [packageFolder],
        destination: stagedArchive,
        cwd: packageStagingDir,
    });
    // Updating an existing ZIP retains deleted asset hashes. Start with a fresh
    // archive and replace the prior output only after compression succeeds.
    fs.copyFileSync(stagedArchive, destinationArchive);
    console.log(`iarf-network.zip created successfully at ${destinationArchive}`);
} catch (err) {
    console.error('Error creating zip:', err);
    process.exitCode = 1;
} finally {
    fs.rmSync(packageStagingDir, { recursive: true, force: true });
}
