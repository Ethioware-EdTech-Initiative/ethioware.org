# Python with real data: a two-day beginner workshop

A free workshop by Ethioware EdTech Initiative for adults (18+) who have never programmed, or have only just started.

By the end, each learner has written a Python program that reads a file of market prices and reports something useful from it.

## What learners will be able to do

After the workshop, a learner can:

1. Write and run a Python program, and read an error message to find the line that broke.
2. Store values in variables and use `if`, `for` and `while` to make a program decide and repeat.
3. Split a problem into functions that take inputs and return results.
4. Use lists and dictionaries to hold and summarise data.
5. Read a CSV file, skip bad rows safely, and answer a question from the data.

We check these with the same ten-question quiz before and after ([quiz.md](quiz.md)) and with the Day 2 project.

## Timetable (6 hours of teaching a day)

| Time | Day 1 | Day 2 |
|---|---|---|
| 8:30 to 10:00 | 1. Values and variables | 5. Lists |
| 10:00 to 10:15 | Break | Break |
| 10:15 to 11:45 | 2. Making decisions | 6. Dictionaries |
| 11:45 to 12:45 | Lunch | Lunch |
| 12:45 to 14:15 | 3. Repeating work | 7. Reading a data file |
| 14:15 to 14:30 | Break | Break |
| 14:30 to 16:00 | 4. Functions | 8. Project: market price report |

Each 90-minute session runs the same way: 15 minutes of live coding, 60 minutes of exercises in pairs with a mentor nearby, and 15 minutes going over answers.

The quiz is done online before Day 1 and again within three days of Day 2, so it takes no teaching time.

## What is in this folder

| Folder or file | What it is |
|---|---|
| [worksheets/](worksheets/) | One worksheet per session, to print or read on screen |
| [exercises/](exercises/) | Starter files that learners complete |
| [solutions/](solutions/) | Worked answers, for mentors |
| [data/market_prices.csv](data/market_prices.csv) | Practice data. The prices are made up |
| [check.py](check.py) | Tells learners if their answers are right |
| [quiz.md](quiz.md) | Before and after quiz, with answers |
| [mentor-guide.md](mentor-guide.md) | How to help, session by session |

## Setting up

Learners work in pairs, so you need one laptop for every two people, with Python 3.9 or newer installed before Day 1. Nothing else has to be installed, and everything works without internet.

1. Open a terminal in this folder.
2. Run `python3 --version`. On Windows, use `python` instead of `python3` everywhere.
3. Open `exercises/s1_variables.py` in any editor. IDLE comes with Python and is fine.
4. Fill in the lines marked `TODO`, save, then run `python3 check.py 1`.

`check.py` takes a session number from 1 to 8.
