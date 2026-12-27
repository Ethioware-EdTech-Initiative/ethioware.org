# 2. Making decisions

**Goal:** make a program choose what to do.

## The idea

A **comparison** gives `True` or `False`.

| Write | It means |
|---|---|
| `==` | is equal to |
| `!=` | is not equal to |
| `<` and `<=` | less than, less than or equal to |
| `>` and `>=` | greater than, greater than or equal to |

`if` runs its lines only when the comparison is `True`. The lines that belong to it are moved in by four spaces.

```python
temperature = 31
if temperature > 30:
    print("Hot")
elif temperature > 18:
    print("Pleasant")
else:
    print("Cold")
```

```text
Hot
```

Python checks from the top and stops at the first `True`, so order matters.

Join comparisons with `and`, `or` and `not`:

```python
age = 20
has_ticket = False
print(age >= 18 and has_ticket)
print(age >= 18 or has_ticket)
```

```text
False
True
```

`%` gives what is left after dividing. It is a quick test for even numbers.

```python
print(7 % 2)
print(8 % 2 == 0)
```

```text
1
True
```

## Watch out

- One `=` stores a value. Two `==` compare.
- Every `if`, `elif` and `else` line ends with a colon.

## Exercises

Open `exercises/s2_decisions.py`. Fill in the four answers, then run `python3 check.py 2`.

## Go further

A year is a leap year if it divides by 4, except years that divide by 100 but not by 400. Write the test. 2024 and 2000 are leap years, and 1900 is not.
