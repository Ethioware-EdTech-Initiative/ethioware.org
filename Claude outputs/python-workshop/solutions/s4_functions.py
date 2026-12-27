"""Session 4 answers."""


def area(width, height):
    """Return the area of a rectangle."""
    return width * height


def fare(distance_km, is_student=False):
    """Return a taxi fare: 20 birr plus 5 birr for each km. Students pay half."""
    cost = 20 + 5 * distance_km
    if is_student:
        cost = cost / 2
    return cost


def grade(score):
    """Return "A" from 85 up, "B" from 70, "C" from 50, and "F" below 50."""
    if score >= 85:
        return "A"
    if score >= 70:
        return "B"
    if score >= 50:
        return "C"
    return "F"


def average(a, b, c):
    """Return the average of three numbers."""
    return (a + b + c) / 3


if __name__ == "__main__":
    print(area(3, 4), fare(6), fare(6, is_student=True), grade(72), average(2, 4, 9))
