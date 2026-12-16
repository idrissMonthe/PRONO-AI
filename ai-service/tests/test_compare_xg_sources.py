from scripts.compare_xg_sources import freeze_features, inside_cone


def test_inside_cone_accepts_a_point_between_the_posts() -> None:
    apex = (100.0, 40.0)
    assert inside_cone((115.0, 40.0), apex) is True
    assert inside_cone((115.0, 41.5), apex) is True


def test_inside_cone_rejects_a_point_outside_the_posts() -> None:
    apex = (100.0, 40.0)
    assert inside_cone((115.0, 10.0), apex) is False
    assert inside_cone((115.0, 70.0), apex) is False


def test_freeze_frame_counts_defenders_and_locates_the_goalkeeper() -> None:
    shot = {
        "location": [100.0, 40.0],
        "shot": {
            "freeze_frame": [
                {"teammate": False, "location": [110.0, 40.0]},
                {"teammate": False, "location": [115.0, 10.0]},
                {"teammate": False, "location": [117.0, 41.0]},
                {"teammate": True, "location": [95.0, 45.0]},
            ]
        },
    }

    total, in_cone, nearest, gk_distance, gk_offset, gk_x = freeze_features(shot)

    assert total == 3.0
    assert in_cone == 2.0
    assert nearest == 10.0
    assert gk_x == 117.0
    assert gk_offset == 1.0
    assert gk_distance > 0.0


def test_missing_freezeframe_uses_safe_defaults() -> None:
    total, in_cone, nearest, _, _, gk_x = freeze_features({"location": [90.0, 40.0], "shot": {}})

    assert total == 0.0
    assert in_cone == 0.0
    assert nearest == 30.0
    assert gk_x == 114.0
