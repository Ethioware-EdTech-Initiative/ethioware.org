# 4. Functions

**Goal:** give a piece of code a name so you can use it again.

## The idea

A **function** takes inputs and gives back a result with `return`.

```python
def to_dollars(birr, rate):
    """Return an amount in dollars."""
    return birr / rate

print(to_dollars(320, 160))
print(to_dollars(80, 160))
```

```text
2.0
0.5
```

An input can have a usual value, so you can leave it out:

```python
def greet(name, greeting="Selam"):
    return f"{greeting}, {name}!"

print(greet("Hana"))
print(greet("Hana", greeting="Hello"))
```

```text
Selam, Hana!
Hello, Hana!
```

## return is not print

`print` shows a value to a person. `return` gives it back to the program, so you can keep using it.

```python
def double(number):
    return number * 2

answer = double(5) + 1
print(answer)
```

```text
11
```

If a function has no `return`, it gives back `None`.

## Exercises

Open `exercises/s4_functions.py`. Complete the four functions, then run `python3 check.py 4`.

Write one function, check it, then start the next.

## End of Day 1

Tell your partner one thing you can do now that you could not do this morning, and one thing that is still unclear. Tell a mentor the unclear one, so we can start Day 2 with it.
