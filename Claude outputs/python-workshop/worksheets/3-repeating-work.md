# 3. Repeating work

**Goal:** use loops so you never copy the same line twice.

## The idea

A **for loop** repeats once for each thing in a group.

```python
for item in ["teff", "coffee", "salt"]:
    print("Buy", item)
```

```text
Buy teff
Buy coffee
Buy salt
```

`range(1, 4)` gives 1, 2 and 3. It stops before the last number.

```python
total = 0
for number in range(1, 4):
    total = total + number
    print("added", number, "total is", total)
```

```text
added 1 total is 1
added 2 total is 3
added 3 total is 6
```

This pattern, start at zero and add inside the loop, is one you will use all the time.

A **while loop** repeats as long as something is `True`. Use it when you don't know how many times you need.

```python
water = 10
days = 0
while water > 0:
    water = water - 3
    days = days + 1
print(days)
```

```text
4
```

## Watch out

If nothing inside a `while` loop changes the test, it never stops. Press Ctrl and C together to stop it.

## Exercises

Open `exercises/s3_loops.py`. Fill in the four answers, then run `python3 check.py 3`.

Stuck? Write down on paper what each variable holds after every turn of the loop.

## Go further

Print the 7 times table from 7 x 1 to 7 x 10, with one line for each.
