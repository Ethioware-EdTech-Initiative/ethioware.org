"""Session 6: dictionaries. Replace each `pass` with your own code."""


def price_of(prices, item):
    """Return the price of item, or 0 if it is not in the dictionary."""
    pass  # TODO: .get() helps


def count_votes(votes):
    """Count each name: ["Sara", "Ali", "Sara"] becomes {"Sara": 2, "Ali": 1}."""
    pass  # TODO: start with an empty dictionary


def bill(prices, basket):
    """Return the total cost. basket looks like {"teff": 2, "coffee": 1}."""
    pass  # TODO: loop over basket.items()


def cheapest(prices):
    """Return the name of the cheapest item."""
    pass  # TODO: keep the best name so far as you loop


if __name__ == "__main__":
    shop = {"teff": 150, "coffee": 600, "tomato": 50}
    print(price_of(shop, "teff"), price_of(shop, "salt"))
    print(count_votes(["Sara", "Ali", "Sara"]))
    print(bill(shop, {"teff": 2, "coffee": 1}), cheapest(shop))
