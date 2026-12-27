"""Session 6 answers."""


def price_of(prices, item):
    """Return the price of item, or 0 if it is not in the dictionary."""
    return prices.get(item, 0)


def count_votes(votes):
    """Count each name: ["Sara", "Ali", "Sara"] becomes {"Sara": 2, "Ali": 1}."""
    counts = {}
    for name in votes:
        counts[name] = counts.get(name, 0) + 1
    return counts


def bill(prices, basket):
    """Return the total cost. basket looks like {"teff": 2, "coffee": 1}."""
    total = 0
    for item, quantity in basket.items():
        total = total + prices[item] * quantity
    return total


def cheapest(prices):
    """Return the name of the cheapest item."""
    best = None
    for item, price in prices.items():
        if best is None or price < prices[best]:
            best = item
    return best


if __name__ == "__main__":
    shop = {"teff": 150, "coffee": 600, "tomato": 50}
    print(price_of(shop, "teff"), price_of(shop, "salt"))
    print(count_votes(["Sara", "Ali", "Sara"]))
    print(bill(shop, {"teff": 2, "coffee": 1}), cheapest(shop))
