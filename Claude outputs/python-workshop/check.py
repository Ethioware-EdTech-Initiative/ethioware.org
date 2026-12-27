"""Check your answers. Usage: python3 check.py 3

Mentors: add --solutions to check the worked answers instead.
"""

import contextlib
import importlib.util
import io
import sys
from pathlib import Path

HERE = Path(__file__).resolve().parent
FILES = {
    1: "s1_variables.py", 2: "s2_decisions.py", 3: "s3_loops.py", 4: "s4_functions.py",
    5: "s5_lists.py", 6: "s6_dictionaries.py", 7: "s7_files.py", 8: "s8_project.py",
}
SHOP = {"teff": 150, "coffee": 600, "tomato": 50}
ROWS = [
    {"market": "X", "item": "teff", "price_birr": 100.0},
    {"market": "Y", "item": "teff", "price_birr": 81.0},
    {"market": "Y", "item": "egg", "price_birr": 12.0},
]


def tests(n, m):
    """Yield (what is checked, how to get the learner's answer, right answer)."""
    if n == 1:
        yield "total", lambda: m.total, 140
        yield "change", lambda: m.change, 60
        yield "full_name", lambda: m.full_name, "Sara Bekele"
        yield "new_price", lambda: m.new_price, 130
        yield "message", lambda: m.message, "Total: 140 birr"
    elif n == 2:
        yield "result", lambda: m.result, "pass"
        yield "size", lambda: m.size, "medium"
        yield "can_join", lambda: m.can_join, False
        yield "is_even", lambda: m.is_even, True
    elif n == 3:
        yield "total", lambda: m.total, 55
        yield "letter_count", lambda: m.letter_count, 3
        yield "weeks", lambda: m.weeks, 7
        yield "countdown", lambda: m.countdown, "3 2 1 go"
    elif n == 4:
        yield "area(3, 4)", lambda: m.area(3, 4), 12
        yield "fare(6)", lambda: m.fare(6), 50
        yield "fare(6, is_student=True)", lambda: m.fare(6, is_student=True), 25
        for score, letter in ((85, "A"), (84, "B"), (70, "B"), (50, "C"), (49, "F")):
            yield f"grade({score})", lambda score=score: m.grade(score), letter
        yield "average(2, 4, 9)", lambda: m.average(2, 4, 9), 5
    elif n == 5:
        yield "biggest_gap([4, 9, 1])", lambda: m.biggest_gap([4, 9, 1]), 8
        yield "only_long(...)", lambda: m.only_long(["teff", "tea", "coffee"], 4), ["teff", "coffee"]
        yield "mean([10, 20]), mean([])", lambda: (m.mean([10, 20]), m.mean([])), (15, None)
        yield "top_three(...)", lambda: m.top_three([55, 90, 70, 88]), [90, 88, 70]
    elif n == 6:
        yield 'price_of(shop, "teff")', lambda: m.price_of(SHOP, "teff"), 150
        yield 'price_of(shop, "salt")', lambda: m.price_of(SHOP, "salt"), 0
        yield "count_votes(...)", lambda: m.count_votes(["Sara", "Ali", "Sara"]), {"Sara": 2, "Ali": 1}
        yield "bill(...)", lambda: m.bill(SHOP, {"teff": 2, "coffee": 1}), 900
        yield "cheapest(shop)", lambda: m.cheapest(SHOP), "tomato"
    elif n == 7:
        yield "number of rows", lambda: len(m.load_rows(m.DATA)), 18
        yield "first item", lambda: m.load_rows(m.DATA)[0]["item"], "coffee"
        yield 'to_number("12.5"), to_number("")', lambda: (m.to_number("12.5"), m.to_number("")), (12.5, None)
        yield 'to_number("3"), to_number("n/a")', lambda: (m.to_number("3"), m.to_number("n/a")), (3.0, None)
        yield "rows with a price", lambda: len(m.clean(m.load_rows(m.DATA))), 16
        yield "first price", lambda: m.clean(m.load_rows(m.DATA))[0]["price_birr"], 620.0
    elif n == 8:
        yield 'average_price(..., "teff")', lambda: m.average_price(ROWS, "teff"), 90.5
        yield 'cheapest_market(..., "teff")', lambda: m.cheapest_market(ROWS, "teff"), "Y"
        yield "report(...)", lambda: m.report(ROWS), (
            "egg: average 12.0 birr, cheapest at Y\nteff: average 90.5 birr, cheapest at Y")


def load(path):
    """Run a learner's file and return it as a module, hiding what it prints."""
    spec = importlib.util.spec_from_file_location(path.stem, path)
    module = importlib.util.module_from_spec(spec)
    with contextlib.redirect_stdout(io.StringIO()):
        spec.loader.exec_module(module)
    return module


def main(args):
    folder = "solutions" if "--solutions" in args else "exercises"
    numbers = [a for a in args if a != "--solutions"]
    if len(numbers) != 1 or not numbers[0].isdigit() or int(numbers[0]) not in FILES:
        print("Give a session number from 1 to 8, for example: python3 check.py 1")
        return 2

    n = int(numbers[0])
    path = HERE / folder / FILES[n]
    try:
        module = load(path)
    except Exception as error:
        print(f"{path.name} stopped with an error: {type(error).__name__}: {error}")
        return 1

    passed = count = 0
    for name, get, right in tests(n, module):
        count += 1
        try:
            answer = get()
        except Exception as error:
            print(f"  Not yet  {name}: {type(error).__name__}: {error}")
            continue
        if answer == right:
            passed += 1
            print(f"  Correct  {name}")
        else:
            print(f"  Not yet  {name}: got {answer!r}, expected {right!r}")
    print(f"{passed} of {count} correct")
    return 0 if passed == count else 1


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
