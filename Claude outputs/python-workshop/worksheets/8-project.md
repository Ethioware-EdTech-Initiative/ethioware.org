# 8. Project: market price report

**Goal:** answer a question from data with a program you wrote.

## Your task

Someone who buys for a small restaurant asks: **what does each item usually cost, and which market is cheapest for it?**

Your program should print this:

```text
coffee: average 625.0 birr, cheapest at Market B
teff: average 148.4 birr, cheapest at Market C
tomato: average 53.0 birr, cheapest at Market B
```

## Steps

1. Open `exercises/s8_project.py` and read it with your partner. `load_prices` is already written.
2. Write `average_price`. Collect the matching prices in a list, then work out the average.
3. Write `cheapest_market`. Group the prices by market in a dictionary, then compare the averages.
4. Write `report`. It uses the other two functions.
5. Run `python3 check.py 8`, then `python3 exercises/s8_project.py`.

Do step 2 and check it before you start step 3.

## Show and tell (last 20 minutes)

Each pair takes one minute to show their report and say one thing that went wrong and how they fixed it.

## Finished early?

Pick one:

- Show which item changed price the most between the two dates.
- Save the report to a file called `report.txt`.
- Collect 10 real prices this week and run your program on them.

## Keep going

- The official Python tutorial: <https://docs.python.org/3/tutorial/>
- Khan Academy, Intro to computer science in Python: <https://www.khanacademy.org/computing/intro-to-python-fundamentals>
