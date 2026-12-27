"""Session 7: reading a data file. Replace each `pass` with your own code."""

import csv
from pathlib import Path

DATA = Path(__file__).resolve().parent.parent / "data" / "market_prices.csv"


def load_rows(path):
    """Return the file as a list of dictionaries, one for each row."""
    pass  # TODO: open the file, then list(csv.DictReader(file))


def to_number(text):
    """Return text as a float, or None if it is not a number."""
    pass  # TODO: try float(text), and use except ValueError


def clean(rows):
    """Return only the rows with a real price, with price_birr as a number."""
    pass  # TODO: use to_number on row["price_birr"]


if __name__ == "__main__":
    rows = load_rows(DATA)
    print("Rows in the file:", rows and len(rows))
    print("Rows with a price:", rows and len(clean(rows) or []))
