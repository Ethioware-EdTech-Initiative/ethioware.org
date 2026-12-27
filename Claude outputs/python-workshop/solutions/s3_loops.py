"""Session 3 answers."""

total = 0
for number in range(1, 11):
    total = total + number

word = "hawassa"
letter_count = 0
for letter in word:
    if letter == "a":
        letter_count = letter_count + 1

saved = 0
weeks = 0
while saved < 1000:
    saved = saved + 150
    weeks = weeks + 1

countdown = ""
for number in range(3, 0, -1):
    countdown = countdown + str(number) + " "
countdown = countdown + "go"

print(total, letter_count, weeks, countdown)
