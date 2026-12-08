"""LeakShield detection engine: Microsoft Presidio (Analyzer + Anonymizer) with spaCy and custom recognizers.

Only masked values and counts ever leave this package; raw detected values stay in memory for the length of one scan.
"""

__version__ = "1.0.0"
