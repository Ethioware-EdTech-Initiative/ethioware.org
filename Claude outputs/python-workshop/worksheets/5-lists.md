# 5. Lists

**Goal:** keep many values together and work through them.

## The idea

A **list** holds values in order. Counting starts at 0.

```python
prices = [55, 48, 60]
print(prices[0])
print(prices[-1])
print(len(prices))
```

```text
55
60
3
```

`append` adds to the end. A **slice** takes a part.

```python
prices = [55, 48, 60]
prices.append(52)
print(prices)
print(prices[:2])
```

```text
[55, 48, 60, 52]
[55, 48]
```

Python has ready-made helpers for lists of numbers:

```python
prices = [55, 48, 60, 52]
print(min(prices), max(prices), sum(prices))
print(sorted(prices))
```

```text
48 60 215
[48, 52, 55, 60]
```

To pick out some values, start with an empty list and add the ones you want:

```python
prices = [55, 48, 60, 52]
low = []
for price in prices:
    if price < 54:
        low.append(price)
print(low)
```

```text
[48, 52]
```

## Watch out

A list of 3 values has positions 0, 1 and 2. Asking for position 3 gives an `IndexError`.

## Exercises

Open `exercises/s5_lists.py`. Complete the four functions, then run `python3 check.py 5`.

## Go further

Write a function that returns the middle value of a sorted list. What should it do when the list has an even number of values?
