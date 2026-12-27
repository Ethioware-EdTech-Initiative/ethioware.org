"""Session 8 project: one possible answer."""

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
    prices = []
    for row in rows:
        if row["item"] == item:
            prices.append(row["price_birr"])
    return round(sum(prices) / len(prices), 2)


def cheapest_market(rows, item):
    """Return the market with the lowest average price for item."""
    by_market = {}
    for row in rows:
        if row["item"] == item:
            by_market.setdefault(row["market"], []).append(row["price_birr"])

    best = None
    best_average = None
    for market, prices in by_market.items():
        market_average = sum(prices) / len(prices)
        if best is None or market_average < best_average:
            best = market
            best_average = market_average
    return best


def report(rows):
    """Return one line of text for each item, in alphabetical order."""
    items = sorted({row["item"] for row in rows})
    lines = []
    for item in items:
        average = average_price(rows, item)
        market = cheapest_market(rows, item)
        lines.append(f"{item}: average {average} birr, cheapest at {market}")
    return "\n".join(lines)


if __name__ == "__main__":
    print(report(load_prices(DATA)))
