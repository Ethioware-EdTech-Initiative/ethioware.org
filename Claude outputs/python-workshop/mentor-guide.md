# Mentor guide

There is at least one mentor for every 10 learners. Please run all the exercises yourself before the day.

## How to help

- Ask "what did you expect, and what happened?" before you look at the code.
- Point at the line, and let the learner type. Never take the keyboard.
- Have them read the last line of the error out loud.
- If someone is stuck for five minutes, give a hint. After ten, work through it with them.
- Swap who types in each pair every 15 minutes, so nobody only watches.
- If a pair finishes early, send them to "Go further".

## If time runs short

Every session can lose its last exercise without affecting the next one. `load_prices` is already written for the project, so a pair that didn't finish Session 7 can still do Session 8.

## Session by session

| Session | Where people get stuck | What to say |
|---|---|---|
| 1. Values and variables | Adding to a number that is still text | "What kind of value is that? How could you check?" (`type()`) |
| 2. Making decisions | `=` instead of `==`, missing colons, wrong order of `elif` | "Read me the test as a sentence." |
| 3. Repeating work | `range` stopping one early, loops that never end | "Write down the value after each turn." |
| 4. Functions | Using `print` instead of `return` | "What does your function give back? Try printing the call." |
| 5. Lists | Counting from 1 instead of 0 | "Which position is the first one?" |
| 6. Dictionaries | `KeyError` when counting | "What is in the dictionary the first time you see this name?" |
| 7. Reading a data file | Forgetting that every value is text | "What kind of value did the file give you?" |
| 8. Project | Starting with `report` | "Which function can you check on its own?" |

## Checking work

- `python3 check.py 4` checks a learner's Session 4 file.
- `python3 check.py 4 --solutions` checks the worked answers.

## Behaviour

The workshop follows Ethioware's code of conduct. If someone reports a problem to you, listen, don't promise to keep it secret, and pass it to an organiser the same day. Reports can also go to info@ethioware.org.
