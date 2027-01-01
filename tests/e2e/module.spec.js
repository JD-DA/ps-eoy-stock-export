// Parcours réel dans le back-office : export, historique, téléchargement, réglages, cron.
const { test, expect } = require('@playwright/test');
const fs = require('fs');

const ADMIN = process.env.PS_ADMIN_PATH || '/admin-dev/';
const EMAIL = process.env.PS_ADMIN_EMAIL || 'demo@example.com';
const PASSWORD = process.env.PS_ADMIN_PASSWORD || 'Demo_pass_2026';

async function openModule(page) {
  await page.goto(ADMIN);
  await page.locator('#email').fill(EMAIL);
  await page.locator('#passwd').fill(PASSWORD);
  await page.locator('#submit_login').click();
  // Le menu fournit le lien signé vers la page du module.
  const link = page.locator('a[href*="AdminEoyStockExport"]').first();
  await link.waitFor({ state: 'attached' });
  await page.goto(await link.getAttribute('href'));
  await expect(page.locator('button[name=submitManualExport]')).toBeVisible();
}

test('exporter, retrouver le fichier et le télécharger deux fois', async ({ page }) => {
  await openModule(page);
  const rows = page.locator('#eoy-exports tbody tr');
  const before = await rows.count();

  await page.locator('button[name=submitManualExport]').click();
  await expect(page.getByText('Export créé.')).toBeVisible();
  await expect(rows).toHaveCount(before + 1);
  await expect(rows.first()).toContainText('Manuel');

  const contents = [];
  for (let i = 0; i < 2; i++) {
    const [download] = await Promise.all([
      page.waitForEvent('download'),
      rows.first().getByText('Télécharger').click(),
    ]);
    expect(download.suggestedFilename()).toMatch(/^stock-manuel-\d{4}-\d{2}-\d{2}-\d{6}\.csv$/);
    contents.push(fs.readFileSync(await download.path(), 'utf8'));
  }
  expect(contents[1]).toBe(contents[0]);
  const lines = contents[0].trimEnd().split('\r\n');
  expect(lines[0]).toBe('\uFEFFRéférence;EAN13;Nom;Déclinaison;Quantité disponible;Quantité réservée;Quantité physique;'
    + "Prix d'achat HT;Valeur du stock HT;Prix de vente HT;Prix de vente TTC;Valeur de vente HT;Valeur de vente TTC;Actif;ID produit;ID déclinaison");
  expect(lines.length).toBeGreaterThan(5);
});

test('enregistrer les réglages', async ({ page }) => {
  await openModule(page);
  await page.locator('#eoy-email').fill('compta@example.com, pas-une-adresse');
  await page.locator('button[name=submitSettings]').click();
  await expect(page.getByText('Adresse e-mail non valide : pas-une-adresse')).toBeVisible();

  await page.locator('#eoy-email').fill('compta@example.com; gerant@example.com');
  await page.locator('#eoy-basis').selectOption('available');
  await page.locator('button[name=submitSettings]').click();
  await expect(page.getByText('Réglages enregistrés.')).toBeVisible();
  await expect(page.locator('#eoy-email')).toHaveValue('compta@example.com, gerant@example.com');
  await expect(page.locator('#eoy-basis')).toHaveValue('available');

  await page.locator('#eoy-basis').selectOption('physical');
  await page.locator('button[name=submitSettings]').click();
  await expect(page.locator('#eoy-basis')).toHaveValue('physical');
});

test('le cron exige le jeton et répond selon la date', async ({ page, request }) => {
  await openModule(page);
  const line = await page.locator('#eoy-cron').innerText();
  expect(line).toMatch(/^\*\/5 0 1 1 \* curl /);
  await expect(page.locator('#eoy-cron-utc')).toHaveText('*/5 23 31 12 *');
  const url = line.match(/"(https?:[^"]+)"/)[1];

  const refused = await request.get(url.replace(/token=[0-9a-f]+/, 'token=faux'));
  expect(refused.status()).toBe(403);

  const accepted = await request.get(url);
  expect(accepted.status()).toBe(200);
  const body = await accepted.json();
  // Le test reste valable s'il est lancé un 1er janvier.
  const isDue = body.shop_time.slice(5, 10) === '01-01';
  expect(isDue ? ['created', 'exists'] : ['not_due']).toContain(body.status);

  await page.reload();
  await expect(page.locator('#eoy-last-cron')).not.toContainText('jamais');
});

test('le téléchargement est refusé sans connexion', async ({ request }) => {
  const response = await request.get(`${ADMIN}index.php?controller=AdminEoyStockExport&downloadExport=1`);
  expect(response.headers()['content-type'] || '').not.toContain('text/csv');
});
