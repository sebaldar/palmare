#!/usr/bin/env python3
"""
Genera le icone delle tre PWA: VENDITE, INVENTARIO e PRODOTTO.

    docker run --rm -v "$PWD:/w" -w /w python:3.12-slim \\
        sh -c 'pip install --quiet pillow && python tools/genera-icone.py'

Perché un generatore e non dei PNG e basta: le icone vanno prodotte in più
misure e in due varianti (piena e "maskable"), e devono restare coerenti fra
loro. Rifarle a mano ad ogni ritocco è il modo sicuro per farle divergere.

Il disegno di VENDITE: codice a barre nei colori del logo Palmare dentro
il mirino dello scanner, su fondo verde (lo stesso theme_color dell'app).
Dice cosa fa l'app e a chi appartiene, e resta leggibile a 48 px sulla
schermata home — cosa che una scritta "Palmare" non farebbe. Le app devono restare distinguibili a colpo d'occhio, anche da qualunque
altra installata sullo stesso telefono.

Il disegno di INVENTARIO: stesso mirino (è pur sempre uno scanner) ma con
dentro un elenco spuntato, su fondo arancio. Quello di PRODOTTO: dei
cartellini, su fondo blu.

Colore E forma cambiano insieme, di proposito. Le tre app si installano fianco
a fianco sulla stessa schermata home e si usano con l'articolo in mano:
scansionare in quella sbagliata significa registrare una vendita mai avvenuta.
L'arancio di INVENTARIO ha sostituito un blu troppo vicino a quello di
PRODOTTO (distanza RGB 58 su 441 possibili): erano indistinguibili a colpo
d'occhio. È stato cambiato quello di INVENTARIO, non di PRODOTTO, perché
l'inventario era nato da un giorno mentre il blu della scheda prodotto è
quello che i clienti vedono da mesi — cambiare l'icona di un'app già
installata la fa sparire da sotto il dito di chi la cerca.

Le icone "maskable" hanno il contenuto entro il cerchio di sicurezza (l'80%
centrale): Android ritaglia l'icona secondo la forma di sistema, e senza quel
margine il disegno viene tagliato.
"""

from PIL import Image, ImageDraw

VERDE = (10, 125, 71)        # #0a7d47, theme_color di frontend/manifest.json
ARANCIO = (194, 65, 12)      # #c2410c, theme_color di frontend-inventario/manifest.json
BLU = (11, 95, 164)          # #0b5fa4, theme_color di frontend-prodotto/manifest.json
BIANCO = (255, 255, 255)

# Campionati dal marchio del negozio: una sequenza arcobaleno. Sostituirli
# con i propri colori è tutto ciò che serve per rifare le icone.
ARCOBALENO = [
    (255, 59, 48),    # M rosso
    (255, 107, 53),   # o arancio
    (245, 166, 35),   # n ambra
    (232, 210, 26),   # d giallo
    (168, 216, 32),   # o lime
    (62, 207, 76),    # b verde
    (46, 217, 195),   # i turchese
    (74, 159, 232),   # m azzurro
]

# Larghezze relative delle barre, separate da spazi di 1 unità. Irregolari
# come in un EAN reale: barre tutte uguali si leggono come una griglia
# arcobaleno, non come un codice.
BARRE = [4, 1, 2, 1, 3, 1, 1, 2, 4, 1, 2, 3]


def mirino(d: ImageDraw.ImageDraw, lato: int, x0: float, y0: float, utile: float) -> None:
    """Quattro angoli, come nell'inquadratura dello scanner."""
    spessore = max(2, round(lato * 0.035))
    braccio = utile * 0.28
    raggio = max(1, round(lato * 0.02))
    for ax, ay, dx, dy in (
        (x0, y0, 1, 1),
        (x0 + utile, y0, -1, 1),
        (x0, y0 + utile, 1, -1),
        (x0 + utile, y0 + utile, -1, -1),
    ):
        d.line([(ax, ay), (ax + dx * braccio, ay)], fill=BIANCO, width=spessore)
        d.line([(ax, ay), (ax, ay + dy * braccio)], fill=BIANCO, width=spessore)
        d.ellipse(
            [ax - raggio, ay - raggio, ax + raggio, ay + raggio], fill=BIANCO
        )


def disegna_vendite(lato: int, margine_sicuro: float) -> Image.Image:
    """margine_sicuro: frazione del lato lasciata libera su ogni bordo."""
    img = Image.new("RGB", (lato, lato), VERDE)
    d = ImageDraw.Draw(img)

    utile = lato * (1 - 2 * margine_sicuro)
    x0 = y0 = lato * margine_sicuro
    mirino(d, lato, x0, y0, utile)

    # --- Codice a barre nei colori del marchio ----------------------------
    zona_x0 = x0 + utile * 0.14
    zona_x1 = x0 + utile * 0.86
    zona_y0 = y0 + utile * 0.24
    altezza = utile * 0.52

    unita = (zona_x1 - zona_x0) / (sum(BARRE) + len(BARRE) - 1)
    x = zona_x0
    for i, peso in enumerate(BARRE):
        larghezza = unita * peso
        d.rectangle(
            [x, zona_y0, x + larghezza, zona_y0 + altezza],
            fill=ARCOBALENO[i % len(ARCOBALENO)],
        )
        x += larghezza + unita  # lo spazio fra le barre è il verde del fondo

    return img


def disegna_inventario(lato: int, margine_sicuro: float) -> Image.Image:
    """Elenco spuntato dentro il mirino: tre righe, ciascuna con la sua
    casella. La forma si legge come "una lista che si sta contando" anche a
    48 px, dove i dettagli di un pennino sparirebbero."""
    img = Image.new("RGB", (lato, lato), ARANCIO)
    d = ImageDraw.Draw(img)

    utile = lato * (1 - 2 * margine_sicuro)
    x0 = y0 = lato * margine_sicuro
    mirino(d, lato, x0, y0, utile)

    zona_x0 = x0 + utile * 0.16
    zona_x1 = x0 + utile * 0.84
    righe = 3
    passo = utile * 0.19
    primo_y = y0 + utile * 0.28
    spessore = max(2, round(utile * 0.085))
    lato_casella = spessore * 1.5

    for i in range(righe):
        y = primo_y + i * passo
        colore = ARCOBALENO[(i * 3) % len(ARCOBALENO)]

        # Casella spuntata: un quadratino pieno del colore della riga.
        d.rounded_rectangle(
            [zona_x0, y, zona_x0 + lato_casella, y + lato_casella],
            radius=max(1, round(lato * 0.015)),
            fill=colore,
        )

        # Riga dell'elenco: lunghezze diverse, come in una lista vera.
        fine = zona_x1 - utile * (0.0 if i == 0 else 0.12 * i)
        d.rounded_rectangle(
            [
                zona_x0 + lato_casella * 1.8,
                y + (lato_casella - spessore) / 2,
                fine,
                y + (lato_casella - spessore) / 2 + spessore,
            ],
            radius=spessore / 2,
            fill=BIANCO,
        )

    return img


def disegna_prodotto(lato: int, margine_sicuro: float) -> Image.Image:
    """Due cartellini sovrapposti dentro il mirino: la forma dice "articoli a
    scaffale" e non si confonde né con le barre di VENDITE né con l'elenco di
    INVENTARIO, nemmeno a 48 px dove i dettagli spariscono."""
    img = Image.new("RGB", (lato, lato), BLU)
    d = ImageDraw.Draw(img)

    utile = lato * (1 - 2 * margine_sicuro)
    x0 = y0 = lato * margine_sicuro
    mirino(d, lato, x0, y0, utile)

    def cartellino(colore, centro_x, centro_y, misura):
        # Disegnato dritto su un livello trasparente e poi ruotato: PIL non sa
        # disegnare un rettangolo inclinato, e il rettangolo ruotato è ciò che
        # rende la sagoma leggibile come "cartellino" invece che come quadrato.
        lato_livello = int(misura * 2)
        livello = Image.new("RGBA", (lato_livello, lato_livello), (0, 0, 0, 0))
        dl = ImageDraw.Draw(livello)

        m = misura / 2
        c = lato_livello / 2
        dl.rounded_rectangle(
            [c - m, c - m, c + m, c + m],
            radius=misura * 0.16,
            fill=colore,
        )
        # Il foro per il filo: è il dettaglio che trasforma un quadrato in un
        # cartellino. Del colore del fondo, così "buca" davvero.
        foro = misura * 0.13
        dl.ellipse(
            [c - m + misura * 0.18 - foro, c - m + misura * 0.18 - foro,
             c - m + misura * 0.18 + foro, c - m + misura * 0.18 + foro],
            fill=BLU + (255,),
        )

        livello = livello.rotate(45, resample=Image.BICUBIC)
        img.paste(livello, (int(centro_x - c), int(centro_y - c)), livello)

    centro = x0 + utile / 2
    # Quello dietro, più piccolo e spostato: dà profondità e dice "più di uno".
    cartellino(ARANCIO, centro + utile * 0.14, y0 + utile * 0.40, utile * 0.34)
    cartellino(BIANCO, centro - utile * 0.06, y0 + utile * 0.52, utile * 0.44)

    return img


def salva(disegno, percorso: str, lato: int, margine: float) -> None:
    disegno(lato, margine).save(percorso, "PNG", optimize=True)
    print(f"  {percorso}  {lato}x{lato}")


def genera(disegno, cartella: str) -> None:
    # Icona piena: il disegno arriva quasi al bordo.
    salva(disegno, f"{cartella}/icon-192.png", 192, 0.08)
    salva(disegno, f"{cartella}/icon-512.png", 512, 0.08)
    # Variante maskable: contenuto entro l'80% centrale, che Android ritaglia.
    salva(disegno, f"{cartella}/icon-maskable-192.png", 192, 0.18)
    salva(disegno, f"{cartella}/icon-maskable-512.png", 512, 0.18)
    # iOS non applica maschere e non gradisce la trasparenza: fondo pieno.
    salva(disegno, f"{cartella}/apple-touch-icon.png", 180, 0.08)


if __name__ == "__main__":
    print("Icone generate:")
    genera(disegna_vendite, "frontend/icons")
    genera(disegna_inventario, "frontend-inventario/icons")
    genera(disegna_prodotto, "frontend-prodotto/icons")
