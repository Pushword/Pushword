import assert from 'node:assert/strict';
import {execFileSync, spawnSync} from 'node:child_process';
import {cp, mkdir, mkdtemp, readFile, rm, writeFile} from 'node:fs/promises';
import {tmpdir} from 'node:os';
import {join} from 'node:path';
import {test} from 'node:test';

test('render commands propagate failures, capture the requested frame and disable telemetry', async () => {
  const directory = await mkdtemp(join(tmpdir(), 'pw-hyperframes-run-'));
  try {
    await cp(new URL('../../src/Resources/motion/', import.meta.url), directory, {recursive: true});
    await writeFile(join(directory, 'timeline.json'), JSON.stringify({width: 64, height: 64, fps: 30, slides: [
      {id: 'only', durationInFrames: 30, transitionInFrames: 0, layers: []},
    ]}));
    await mkdir(join(directory, 'node_modules/hyperframes/bin'), {recursive: true});
    await writeFile(join(directory, 'node_modules/hyperframes/package.json'), JSON.stringify({
      name: 'hyperframes', type: 'module', exports: {'./package.json': './package.json'},
    }));
    await writeFile(join(directory, 'node_modules/hyperframes/bin/hyperframes.mjs'), `
      import {writeFileSync} from 'node:fs';
      import {resolve} from 'node:path';
      const args = process.argv.slice(2);
      writeFileSync('invocation.json', JSON.stringify({args, telemetry: process.env.HYPERFRAMES_NO_TELEMETRY}));
      if (args[0] === 'render') process.exit(7);
      writeFileSync('out/snapshot.png', 'captured frame');
      console.log(JSON.stringify({ok: true, frames: [{path: resolve('out/snapshot.png')}]}));
    `);
    const run = (...args) => spawnSync(process.execPath, [join(directory, 'src/run.mjs'), ...args], {encoding: 'utf8'});
    assert.equal(run('render').status, 7, 'a failed renderer must never report success');
    const still = run('still', '--frame=29');
    assert.equal(still.status, 0, still.stderr);
    assert.equal(JSON.parse(still.stdout).frame, 29);
    assert.equal(await readFile(join(directory, 'out/preview.png'), 'utf8'), 'captured frame');
    const invocation = JSON.parse(await readFile(join(directory, 'invocation.json'), 'utf8'));
    assert.equal(invocation.telemetry, '1');
    assert.equal(invocation.args[0], 'snapshot');
    assert.equal(Number(invocation.args[invocation.args.indexOf('--at') + 1]), 29 / 30);
    for (const option of ['--frame=-1', '--frame=30', '--frame=0.5', '--frame=abc']) {
      const invalid = run('still', option);
      assert.equal(invalid.status, 1);
      assert.match(invalid.stderr, /--frame must be an integer from 0 to 29/);
    }
  } finally {
    await rm(directory, {recursive: true, force: true});
  }
});

test('a finished render loses the tags of the renderer and of the encoder', async () => {
  const directory = await mkdtemp(join(tmpdir(), 'pw-hyperframes-tags-'));
  try {
    await cp(new URL('../../src/Resources/motion/', import.meta.url), directory, {recursive: true});
    await writeFile(join(directory, 'timeline.json'), JSON.stringify({width: 64, height: 64, fps: 30, slides: [
      {id: 'only', durationInFrames: 30, transitionInFrames: 0, layers: []},
    ]}));
    await mkdir(join(directory, 'node_modules/hyperframes/bin'), {recursive: true});
    await writeFile(join(directory, 'node_modules/hyperframes/package.json'), JSON.stringify({
      name: 'hyperframes', type: 'module', exports: {'./package.json': './package.json'},
    }));
    await writeFile(join(directory, 'node_modules/hyperframes/bin/hyperframes.mjs'), `
      import {execFileSync} from 'node:child_process';
      import {mkdirSync, writeFileSync} from 'node:fs';
      const args = process.argv.slice(2);
      const output = args.findLast((arg, index) => ['-o', '--output'].includes(args[index - 1]) || arg.startsWith('--output=')).replace('--output=', '');
      mkdirSync('out', {recursive: true});
      if (output.includes('broken')) {
        writeFileSync(output, 'not a video');
        process.exit(0);
      }
      writeFileSync('chapters.txt', ';FFMETADATA1\\n[CHAPTER]\\nTIMEBASE=1/1000\\nSTART=0\\nEND=200\\ntitle=SECRET-METADATA\\n');
      execFileSync('ffmpeg', ['-v', 'error', '-y', '-f', 'lavfi', '-i', 'color=red:s=64x64:d=0.2', '-i', 'chapters.txt', '-map_chapters', '1',
        ...(output.endsWith('.webm') ? ['-c:v', 'libvpx', '-metadata:s:v:0', 'alpha_mode=1'] : ['-c:v', 'libx264', '-movflags', '+use_metadata_tags']),
        '-metadata', 'title=SECRET-METADATA', output]);
    `);
    for (const [file, ...options] of [['out/video.mp4'], ['out/a.mp4', '--output', 'out/a.mp4'], ['out/b.mp4', '--output=out/b.mp4'], ['out/c.webm', '-o', 'out/c.webm'], ['out/d.mov', '-o', 'out/d.mov']]) {
      const render = spawnSync(process.execPath, [join(directory, 'src/run.mjs'), 'render', ...options], {encoding: 'utf8'});
      assert.equal(render.status, 0, render.stderr);
      const bytes = await readFile(join(directory, file), 'latin1');
      assert.doesNotMatch(bytes, /SECRET-METADATA|x264|Lav[cf]\d/, file);
      const probe = JSON.parse(execFileSync('ffprobe', ['-v', 'error', '-count_frames', '-show_entries', 'stream=nb_read_frames:stream_tags=alpha_mode', '-of', 'json', join(directory, file)], {encoding: 'utf8'}));
      assert(Number(probe.streams[0].nb_read_frames) > 0, `${file} still plays`);
      if (file.endsWith('.webm')) assert.equal(probe.streams[0].tags.alpha_mode ?? probe.streams[0].tags.ALPHA_MODE, '1', 'transparency depends on this tag');
    }
    const broken = spawnSync(process.execPath, [join(directory, 'src/run.mjs'), 'render', '--output=out/broken.mp4'], {encoding: 'utf8'});
    assert.notEqual(broken.status, 0, 'a render that cannot be cleaned must not report success');
  } finally {
    await rm(directory, {recursive: true, force: true});
  }
});
