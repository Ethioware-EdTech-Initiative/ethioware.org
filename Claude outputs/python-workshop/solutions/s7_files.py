"""Session 7 answers."""

import csv
from pathlib import Path

DATA = Path(__file__).resolve().parent.parent / "data" / "market_prices.csv"


def load_rows(path):
    """Return the file as a list of dictionaries, one for each row."""
    with open(path, newline="", encoding="utf-8") as file:
        return list(csv.DictReader(file))


def to_number(text):
    """Return text as a float, or None if it is not a number."""
    try:
        return float(text)
    except ValueError:
        return None


def clean(rows):
    """Return only the rows with a real price, with price_birr as a number."""
    good = []
    for row in rows:
        price = to_number(row["price_birr"])
        if price is not None:
            good.append({**row, "price_birr": price})
    return good


if __name__ == "__main__":
    rows = load_rows(DATA)
    print("Rows in the file:", len(rows))
    print("Rows with a price:", len(clean(rows)))
