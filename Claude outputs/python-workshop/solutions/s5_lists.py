"""Session 5 answers."""


def biggest_gap(numbers):
    """Return the largest number minus the smallest."""
    return max(numbers) - min(numbers)


def only_long(words, length):
    """Return a new list with only the words that have at least `length` letters."""
    kept = []
    for word in words:
        if len(word) >= length:
            kept.append(word)
    return kept


def mean(numbers):
    """Return the average of a list. Return None if the list is empty."""
    if len(numbers) == 0:
        return None
    return sum(numbers) / len(numbers)


def top_three(scores):
    """Return the three highest scores, highest first."""
    return sorted(scores, reverse=True)[:3]


if __name__ == "__main__":
    print(biggest_gap([4, 9, 1]), only_long(["teff", "tea", "coffee"], 4))
    print(mean([10, 20]), mean([]), top_three([55, 90, 70, 88]))
