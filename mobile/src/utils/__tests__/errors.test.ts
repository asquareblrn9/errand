import { Alert } from 'react-native';
import { apiMessage, loadFailed } from '../errors';

describe('apiMessage', () => {
  it('uses the server message', () => {
    expect(apiMessage({ response: { data: { message: 'Insufficient balance.' } } }, 'x')).toBe('Insufficient balance.');
  });
  it('explains a missing response as a connection problem', () => {
    expect(apiMessage(new Error('Network Error'), 'x')).toMatch(/connection/i);
  });
  it('falls back when the server sent no message', () => {
    expect(apiMessage({ response: { status: 500, data: {} } }, 'Fallback')).toBe('Fallback');
  });
});

describe('loadFailed', () => {
  it('alerts at most once every 10 seconds', () => {
    const alert = jest.spyOn(Alert, 'alert').mockImplementation(() => {});
    jest.spyOn(console, 'warn').mockImplementation(() => {});
    loadFailed('your wallet', new Error('a'));
    loadFailed('your wallet', new Error('b'));
    expect(alert).toHaveBeenCalledTimes(1);
  });
});
