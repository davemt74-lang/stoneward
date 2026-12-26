"""Check the exact directions sent with hero images without contacting a provider."""
import json
import os
import re
import subprocess
from pathlib import Path

root = Path(os.environ.get('SF_STREAM_ROOT', Path(__file__).resolve().parents[1]))
php = os.environ.get('SF_TEST_PHP', 'php')


def directions(rows):
    result = subprocess.run([php, '-r', """
        define('SF_ROOT',getcwd());
        require SF_ROOT.'/api/runway-hero.php';
        $rows=json_decode(stream_get_contents(STDIN),true,64,JSON_THROW_ON_ERROR);
        $prompts=[];
        foreach($rows as $row)$prompts[]=sf_runway_motion_prompt(...$row);
        $samples=[];
        foreach(sf_runway_scenes() as $scene=>$data)$samples[$scene]=sf_runway_direction($scene);
        $portrait=sf_runway_direction('welcome','A singer stands on the right.');
        echo json_encode([$prompts,$samples,$portrait],JSON_THROW_ON_ERROR);
    """], cwd=root, input=json.dumps(rows), capture_output=True, text=True, check=True)
    return json.loads(result.stdout)


if __name__ == '__main__':
    silver = 'A narrow band of silver light crosses the clouds.'
    water = 'A faint reflection moves across the water.'
    prompts, samples, portrait = directions([
        (silver, 'A guitarist on the left and a close-up of a man on the right.', 'acoustic', 5),
        ('Subtle motion. Preserve the exact composition.', 'A portrait on the right.', 'welcome', 10),
        ('', 'On the left a woman is in focus.', 'bright', 5),
        (water, 'Sunlight reflects on the water.', 'acoustic', 5),
        (silver, 'Clouds above the horizon. No people are visible.', 'electric', 5),
        ('A singer steps into the light.', 'An abstract pattern of warm colors.', 'bright', 5),
        ('', 'A portrait-oriented image of a desert, without people.', 'reflective', 5),
        ('', '', 'welcome', 5),
        ('https://invalid.example/light', 'A vinyl record on a turntable.', 'welcome', 5),
        ('A camera arcs around the foreground.', 'A person stands right of a second person.', 'acoustic', 5),
        ('Light sweeps across the piano.', 'Abstract waves in blue and gold.', 'acoustic', 5),
        ('', 'A singer on the left, a close-up of a man on the right with a white shirt.', 'bright', 5),
    ])
    assert prompts[0].startswith('The person on the right turns their head') and silver in prompts[0]
    assert 'same face stays in focus on the right' in prompts[0]
    assert 'eye contact' in prompts[1] and 'nods once' in prompts[1] and '10-second' in prompts[1]
    assert prompts[2].startswith('The person on the left')
    assert prompts[11].startswith('The person on the right')
    print('PASS a visible head turn, gaze and nod target the correct person and retain face placement')
    assert prompts[3].startswith('Ripples') and water in prompts[3]
    assert prompts[4].startswith('Clouds move') and silver in prompts[4]
    assert prompts[5].startswith('The shapes flow')
    assert all(re.search(r'foreground|nearby details', p, re.I) for p in prompts[6:8])
    assert all(not re.search(r'person|singer|face|nods|eye contact', p, re.I) for p in prompts[3:9])
    assert prompts[8].startswith('The record spins') and 'invalid.example' not in prompts[8]
    print('PASS landscapes, abstract artwork and unknown images get grounded motion and parallax')
    assert prompts[10].startswith('The shapes flow') and 'piano' not in prompts[10]
    assert 'camera arcs' in prompts[9] and prompts[9].count('camera arcs') == 1
    assert all(len(p)<550 and not re.search(r'subtle|exact composition|no text|preserve', p, re.I) for p in prompts)
    assert len(samples)==5 and all('5-second' in s['prompt'] and len(s['line'])<=50 for s in samples.values())
    assert 'stage light' in samples['electric']['prompt']
    assert portrait['line']==samples['welcome']['line'] and 'eye contact' in portrait['prompt']
    print('PASS conflicting cues are dropped and five-second public samples retain their original scripts')
