#!/usr/bin/env node
require('dotenv').config();

const ftp          = require('basic-ftp');
const path         = require('path');
const fs           = require('fs');
const { execSync } = require('child_process');

const DRY_RUN = process.argv.includes('--dry-run');
const ROOT    = __dirname;

// ---------- guard: production = origin/main ----------
// Another branch or uncommitted work would overwrite what is live (the old --changed mode uploaded exactly that, so it is gone).
// Deploy from a clean checkout:  git fetch origin && git worktree add --detach <dir> origin/main
if (!DRY_RUN) {
  const git = (args) => execSync(`git ${args}`, { cwd: ROOT, encoding: 'utf8' }).trim();
  let why = '';
  try {
    git('fetch -q origin main');
    if (git('rev-parse HEAD') !== git('rev-parse origin/main')) why = 'HEAD is not origin/main';
    else if (git('status --porcelain')) why = 'the working tree has uncommitted or untracked files';
  } catch (err) {
    why = 'git check failed: ' + err.message;
  }
  if (why) {
    console.error(`Deploy refused: ${why}.`);
    console.error('Deploy only from a clean checkout of origin/main: git fetch origin && git worktree add --detach <dir> origin/main');
    process.exit(1);
  }
}

const SKIP = new Set([
  'node_modules',
  '.git',
  '.github',
  '.env',
  '.env.example',
  'deploy.js',
  'package.json',
  'package-lock.json',
  '.gitignore',
  'readme.md',
  'CLAUDE.md',

  // dev-only; these must not be reachable over HTTP on production.
  // 'scripts' / 'tools' exist only at the repo root - no nested dirs share those names.
  'scripts',
  'tools',
]);

const {
  FTP_HOST,
  FTP_USER,
  FTP_PASSWORD,
  FTP_PORT        = '21',
  FTP_SECURE      = 'false',
  FTP_REMOTE_PATH,
} = process.env;

const required = { FTP_HOST, FTP_USER, FTP_PASSWORD, FTP_REMOTE_PATH };
const missing  = Object.entries(required).filter(([, v]) => !v).map(([k]) => k);
if (missing.length) {
  console.error('Missing required env vars: ' + missing.join(', '));
  console.error('Copy .env.example to .env and fill in the values.');
  process.exit(1);
}

// ---------- full-tree mode ----------

function listLocal(localDir) {
  return fs.readdirSync(localDir, { withFileTypes: true })
    .filter(e => !SKIP.has(e.name))
    .sort((a, b) => a.name.localeCompare(b.name));
}

async function uploadDir(client, localDir, remoteDir) {
  await client.ensureDir(remoteDir);

  const entries = listLocal(localDir);

  for (const e of entries) {
    if (!e.isFile()) continue;
    const localPath = path.join(localDir, e.name);
    await client.uploadFrom(localPath, e.name);
    console.log(`  upload  ${remoteDir}/${e.name}`);
  }

  for (const e of entries) {
    if (!e.isDirectory()) continue;
    const localPath  = path.join(localDir, e.name);
    const remotePath = `${remoteDir}/${e.name}`;
    await uploadDir(client, localPath, remotePath);
  }
}

function walkDry(localDir, remoteDir) {
  for (const e of listLocal(localDir)) {
    const localPath  = path.join(localDir, e.name);
    const remotePath = `${remoteDir}/${e.name}`;
    if (e.isDirectory()) {
      console.log(`  mkdir   ${remotePath}`);
      walkDry(localPath, remotePath);
    } else {
      console.log(`  upload  ${remotePath}`);
    }
  }
}

// ---------- main ----------

async function main() {
  console.log(`Mode:        ${DRY_RUN ? 'DRY-RUN FULL (no FTP connection)' : 'LIVE FULL'}`);
  console.log(`Host:        ${FTP_HOST}:${FTP_PORT} (secure=${FTP_SECURE})`);
  console.log(`User:        ${FTP_USER}`);
  console.log(`Remote path: ${FTP_REMOTE_PATH}`);
  console.log(`Skipping:    ${[...SKIP].join(', ')}`);
  console.log('');

  if (DRY_RUN) {
    walkDry(ROOT, FTP_REMOTE_PATH);
    console.log('\nDry run complete. No files were uploaded.');
    return;
  }

  const client = new ftp.Client();
  client.ftp.verbose = false;

  try {
    await client.access({
      host:     FTP_HOST,
      port:     Number(FTP_PORT),
      user:     FTP_USER,
      password: FTP_PASSWORD,
      secure:   FTP_SECURE === 'true',
    });
    await uploadDir(client, ROOT, FTP_REMOTE_PATH);
    console.log('\nDeploy complete.');
  } catch (err) {
    console.error('Deploy failed:', err.message);
    process.exitCode = 1;
  } finally {
    client.close();
  }
}

main();
