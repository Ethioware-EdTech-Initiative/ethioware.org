"""Session 2 answers."""

score = 64
if score >= 50:
    result = "pass"
else:
    result = "try again"

number = 99
if number < 10:
    size = "small"
elif number < 100:
    size = "medium"
else:
    size = "large"

age = 19
registered = False
can_join = age >= 18 and registered

count = 14
is_even = count % 2 == 0

print(result, size, can_join, is_even)
