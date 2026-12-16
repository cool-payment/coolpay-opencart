import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';

/** The plugin lab folder: secrets, PHP, the OpenCart site, screenshots. */
export const LAB_DIR = process.env.COOLPAY_LAB_DIR || path.join(os.homedir(), '.local/share/coolpay-plugin-lab');
export const SITE_URL = process.env.OC_SITE_URL || 'http://localhost:8083';
export const SHOP_DIR = process.env.OC_SHOP_DIR || path.join(LAB_DIR, 'sites/opencart');
export const PHP = process.env.OC_PHP || path.join(LAB_DIR, 'bin/php');
export const SCREENSHOT_DIR = process.env.SCREENSHOT_DIR || path.join(LAB_DIR, 'screenshots/opencart');
export const EXTENSION_ZIP = process.env.COOLPAY_EXTENSION_ZIP || path.join(__dirname, '..', '..', 'dist', 'coolpay.ocmod.zip');

/** Reads a KEY=VALUE file from the lab secrets folder. Values are never printed. */
export function readSecrets(name: string): Record<string, string> {
  const file = path.join(LAB_DIR, 'secrets', name);
  const out: Record<string, string> = {};
  for (const line of fs.readFileSync(file, 'utf8').split('\n')) {
    const match = /^([A-Z0-9_]+)=(.*)$/.exec(line.trim());
    if (match) out[match[1]] = match[2].replace(/^['"]|['"]$/g, '');
  }
  return out;
}

export const merchant = () => readSecrets('opencart.env');
export const admin = () => readSecrets('oc-admin.env');
export const customer = () => readSecrets('oc-customer.env');

export function shot(name: string): string {
  fs.mkdirSync(SCREENSHOT_DIR, { recursive: true });
  return path.join(SCREENSHOT_DIR, name);
}
