# 1. Values and variables

**Goal:** store values, do sums with them, and print a clear message.

## The idea

A **variable** is a name for a value. Python has different kinds of value, and three are enough for today:

| Kind | Example | Called |
|---|---|---|
| Text | `"teff"` | `str` |
| Whole number | `4` | `int` |
| Decimal number | `12.5` | `float` |

```python
item = "teff"
price = 150
kilos = 3
print(price * kilos)
print(item, "costs", price * kilos, "birr")
```

```text
450
teff costs 450 birr
```

An **f-string** puts values inside text. Write `f` before the quote and use `{ }` around each value.

```python
name = "Sara"
age = 21
print(f"{name} is {age} years old")
```

```text
Sara is 21 years old
```

## Watch out

Text that looks like a number is still text. Use `int()` to turn it into a number.

```python
typed = "50"
print(typed + "1")
print(int(typed) + 1)
```

```text
501
51
```

## Read an error

Run this on purpose. The last line of the error says what went wrong, and the line above it shows where.

```python
print(pricee)
```

It ends with `NameError: name 'pricee' is not defined`. Usually that means a spelling mistake.

## Exercises

Open `exercises/s1_variables.py`. Fill in the five answers, then run `python3 check.py 1`.

## Go further

Use `input("Your name: ")` to ask for a name, then greet that person. What kind of value does `input` give you?
