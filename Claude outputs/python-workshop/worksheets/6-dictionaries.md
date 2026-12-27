# 6. Dictionaries

**Goal:** look values up by name instead of by position.

## The idea

A **dictionary** links a key to a value.

```python
prices = {"teff": 150, "coffee": 600}
print(prices["teff"])
prices["salt"] = 30
print(len(prices))
```

```text
150
3
```

Asking for a key that is not there gives a `KeyError`. `get` lets you choose what to use instead.

```python
prices = {"teff": 150}
print(prices.get("teff", 0))
print(prices.get("sugar", 0))
```

```text
150
0
```

Go through keys and values together with `items()`:

```python
prices = {"teff": 150, "coffee": 600}
for item, price in prices.items():
    print(f"{item}: {price} birr")
```

```text
teff: 150 birr
coffee: 600 birr
```

## Counting

This pattern counts anything, from votes to words:

```python
counts = {}
for letter in "banana":
    counts[letter] = counts.get(letter, 0) + 1
print(counts)
```

```text
{'b': 1, 'a': 3, 'n': 2}
```

## Exercises

Open `exercises/s6_dictionaries.py`. Complete the four functions, then run `python3 check.py 6`.

## Go further

Count how often each word appears in a sentence. `"one two one".split()` gives you a list of words.
