"""Session 8 project: a market price report. Replace each `pass` with your own code.

The first part is done for you, so you can start even if Session 7 is unfinished.
"""

import csv
from pathlib import Path

DATA = Path(__file__).resolve().parent.parent / "data" / "market_prices.csv"


def load_prices(path):
    """Return the rows that have a real price, with price_birr as a number."""
    good = []
    with open(path, newline="", encoding="utf-8") as file:
        for row in csv.DictReader(file):
            try:
                row["price_birr"] = float(row["price_birr"])
            except ValueError:
                continue
            good.append(row)
    return good


def average_price(rows, item):
    """Return the average price of item across all rows, rounded to 2 decimals."""
    pass  # TODO


def cheapest_market(rows, item):
    """Return the market with the lowest average price for item."""
    pass  # TODO


def report(rows):
    """Return one line of text for each item, in alphabetical order, such as:

    coffee: average 625.0 birr, cheapest at Market B
    """
    pass  # TODO: join the lines with "\n"


if __name__ == "__main__":
    print(report(load_prices(DATA)))

# Finished? Pick one:
# - Show which item changed price the most between the two dates.
# - Save the report to a file called report.txt.
# - Collect 10 real prices and run your program on them.
