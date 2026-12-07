"""capturas.py - Capturas del dashboard en distintos momentos de la demo (lo usa el CI).

    python docker/capturas.py <url> <carpeta> <fase>

fase: normal | contingencia | fallas
"""
import sys
from playwright.sync_api import sync_playwright

url, carpeta, fase = sys.argv[1], sys.argv[2], sys.argv[3]
errores = []

with sync_playwright() as p:
    nav = p.chromium.launch()
    pag = nav.new_page(viewport={'width': 1360, 'height': 900}, device_scale_factor=1.5, locale='es-MX',
                       timezone_id='America/Mexico_City')
    pag.on('console', lambda m: errores.append(f'{m.type}: {m.text}') if m.type == 'error' else None)
    pag.on('pageerror', lambda e: errores.append(f'pageerror: {e}'))
    pag.goto(url, wait_until='networkidle')
    pag.wait_for_selector('.disp .tarjeta')
    pag.wait_for_timeout(5000)                       # dos o tres actualizaciones en vivo
    pag.screenshot(path=f'{carpeta}/{fase}_dashboard.png', full_page=True)
    if fase == 'normal':
        pag.click('.vars .tarjeta:has-text("Temperatura")')
        pag.wait_for_timeout(1500)
        pag.locator('.grafica').screenshot(path=f'{carpeta}/{fase}_grafica_temperatura.png')
    if fase == 'contingencia':
        pag.locator('.grafica').screenshot(path=f'{carpeta}/{fase}_grafica_pm25.png')
    nav.close()

with open(f'{carpeta}/{fase}_consola.txt', 'w') as f:
    f.write('\n'.join(errores) or 'sin errores en la consola del navegador\n')
print(f'{fase}: capturas listas; errores de consola: {len(errores)}')
sys.exit(1 if errores else 0)
