# 7. Reading a data file

**Goal:** load real-looking data and deal with the messy parts.

## The idea

A **CSV file** is a table saved as plain text. Open `data/market_prices.csv` in an editor first and look at it. The first line names the columns. The prices are made up.

`csv.DictReader` turns each row into a dictionary. Here we use text in place of a file, so you can see what goes in:

```python
import csv
import io

text = "item,price_birr\nteff,150\ntomato,\n"
rows = list(csv.DictReader(io.StringIO(text)))
print(rows[0]["item"], rows[0]["price_birr"])
print(len(rows))
```

```text
teff 150
2
```

With a real file, open it like this. `with` closes the file for you.

```python
with open("data/market_prices.csv", newline="", encoding="utf-8") as file:
    rows = list(csv.DictReader(file))
```

## Real data has gaps

Everything in a CSV file arrives as text, and some prices are missing. `float("")` stops the program with a `ValueError`. Use `try` and `except` to catch it:

```python
for text in ["150", "", "n/a"]:
    try:
        print(float(text))
    except ValueError:
        print("no price")
```

```text
150.0
no price
no price
```

## Think first

Two of the 18 rows have no price. What goes wrong if you count a missing price as 0? Talk about it with your partner before you write any code.

## Exercises

Open `exercises/s7_files.py`. Complete the three functions, then run `python3 check.py 7`.

## Go further

Print the rows you skipped, so a person could go back and fix them.
