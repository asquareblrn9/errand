const mockResize = jest.fn();
const mockSaveAsync = jest.fn(async () => ({ uri: 'file:///out.jpg', width: 1600, height: 1200 }));
jest.mock('expo-image-manipulator', () => ({
  SaveFormat: { JPEG: 'jpeg' },
  ImageManipulator: {
    manipulate: jest.fn(() => ({ resize: mockResize, renderAsync: async () => ({ saveAsync: mockSaveAsync }) })),
  },
}));

// eslint-disable-next-line import/first
import { prepareUpload } from '../uploadImage';

beforeEach(() => jest.clearAllMocks());

it('shrinks large photos to 1600px JPEG', async () => {
  const file = await prepareUpload({ uri: 'file:///in.heic', width: 4032, height: 3024, type: 'image', mimeType: 'image/heic' }, 'avatar');
  expect(mockResize).toHaveBeenCalledWith({ width: 1600 });
  expect(mockSaveAsync).toHaveBeenCalledWith({ compress: 0.8, format: 'jpeg' });
  expect(file).toEqual({ uri: 'file:///out.jpg', name: 'avatar.jpg', type: 'image/jpeg' });
});

it('resizes portrait photos by height', async () => {
  await prepareUpload({ uri: 'file:///in.jpg', width: 3000, height: 4000, type: 'image' });
  expect(mockResize).toHaveBeenCalledWith({ height: 1600 });
});

it('keeps small photos at their size', async () => {
  await prepareUpload({ uri: 'file:///in.jpg', width: 800, height: 600, type: 'image' });
  expect(mockResize).not.toHaveBeenCalled();
});

it('passes videos through', async () => {
  const file = await prepareUpload({ uri: 'file:///clip.mp4', type: 'video', mimeType: 'video/mp4', fileName: 'clip.mp4' });
  expect(file).toEqual({ uri: 'file:///clip.mp4', name: 'clip.mp4', type: 'video/mp4' });
});
